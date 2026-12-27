<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Minimal MCP JSON-RPC server with scoped query and optional mutation tools.
 *
 * Supported methods:
 * - initialize
 * - tools/list
 * - tools/call (query tools and explicitly registered write operations)
 * - resources/list
 * - ping
 */
class McpServerService
{
    private const PROTOCOL_VERSION = '2024-11-05';
    private const SERVER_NAME = 'controleonline-mcp';
    private const SERVER_VERSION = '1.0.0';
    public const WRITE_SCOPE = 'mcp:write';
    /** Request attribute set by api-platform-users' OAuthTenantRequestListener for OAuth bearer requests. */
    private const OAUTH_SCOPES_ATTRIBUTE = 'oauth_scopes';
    /** Arguments that name a ControleOnline company (People id) in tools/call; see companyOutsideScope(). */
    private const COMPANY_ARGUMENTS = ['company_id', 'provider_id', 'destination_company_id'];
    /**
     * Super-admin C3PO monitor tools: their company_id is a C3PO monitor id, not a ControleOnline company,
     * so the company scope does not apply (the tools check the super admin themselves).
     */
    private const EXTERNAL_COMPANY_ID_TOOLS = ['c3po_companies', 'c3po_services', 'c3po_service', 'c3po_incidents'];

    public function __construct(
        private readonly bool $readOnly = true,
        private readonly ?McpCompanyScopeProviderInterface $companyScopeProvider = null,
        private readonly ?McpBusinessTools $businessTools = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?McpWikiTools $wikiTools = null,
        /** @var iterable<McpToolProviderInterface> */
        #[AutowireIterator('controleonline.mcp_tool_provider')]
        private readonly iterable $toolProviders = [],
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function discovery(): array
    {
        return [
            'name' => self::SERVER_NAME,
            'version' => self::SERVER_VERSION,
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities' => [
                'tools' => new \stdClass(),
                'resources' => new \stdClass(),
            ],
            'readOnly' => $this->isReadOnly(),
            'writeScopeGranted' => $this->hasWriteScope(),
            'endpoint' => '/mcp',
            'transport' => 'http',
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        $id = $payload['id'] ?? null;
        $method = $payload['method'] ?? null;
        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];

        if ($method === null || $method === '') {
            return $this->error($id, -32600, 'Invalid Request');
        }

        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params),
                'notifications/initialized' => null,
                'ping' => new \stdClass(),
                'tools/list' => $this->toolsList(),
                'tools/call' => $this->toolsCall($params),
                'resources/list' => $this->resourcesList(),
                default => throw new \InvalidArgumentException("Method not found: {$method}"),
            };

            if ($method === 'notifications/initialized') {
                return ['jsonrpc' => '2.0'];
            }

            return [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => $result,
            ];
        } catch (\InvalidArgumentException $e) {
            return $this->error($id, -32601, $e->getMessage());
        } catch (\Throwable $e) {
            // Keep database, tenant and entity details out of MCP responses.
            $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            $this->logger?->error('MCP request failed', [
                'method' => is_string($method) ? $method : null,
                'tool' => is_string($params['name'] ?? null) ? $params['name'] : null,
                'dataset' => is_string($arguments['dataset'] ?? null) ? $arguments['dataset'] : null,
                'exception_class' => $e::class,
                'exception_code' => $e->getCode(),
            ]);
            return $this->error($id, -32603, 'Internal server error');
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        return [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities' => [
                'tools' => new \stdClass(),
                'resources' => new \stdClass(),
            ],
            'serverInfo' => [
                'name' => self::SERVER_NAME,
                'version' => self::SERVER_VERSION,
            ],
            'instructions' => $this->isReadOnly()
                ? 'ControleOnline MCP server — read-only query tools only. Use tools/list then tools/call.'
                : 'ControleOnline MCP server — query and explicitly authorized business write tools. Use tools/list then tools/call.',
        ];
    }

    /**
     * @return array{tools: list<array<string, mixed>>}
     */
    private function toolsList(): array
    {
        return [
            'tools' => [
                [
                    'name' => 'list_my_companies',
                    'description' => 'Lists only enabled companies the authenticated user can access. Use this to resolve the company before querying its data.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => new \stdClass(),
                        'additionalProperties' => false,
                    ],
                ],
                [
                    'name' => 'health_check',
                    'description' => 'Returns API health and MCP server status (read-only).',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => new \stdClass(),
                        'additionalProperties' => false,
                    ],
                ],
                // Business data tools only where the app wires McpBusinessTools (a monitor-only app passes null).
                ...($this->businessTools !== null ? McpBusinessTools::definitions(!$this->isReadOnly()) : []),
                ...($this->businessTools?->canLinkedIn()
                    ? McpBusinessTools::linkedInDefinitions(!$this->isReadOnly())
                    : []),
                ...($this->businessTools?->canMercadoLivre()
                    ? McpBusinessTools::mercadoLivreDefinitions(!$this->isReadOnly())
                    : []),
                ...($this->businessTools?->canMarketing()
                    ? McpBusinessTools::marketingDefinitions(!$this->isReadOnly())
                    : []),
                ...($this->businessTools?->canAmazon()
                    ? McpBusinessTools::amazonDefinitions(!$this->isReadOnly())
                    : []),
                ...($this->businessTools?->canShopee()
                    ? McpBusinessTools::shopeeDefinitions(!$this->isReadOnly())
                    : []),
                ...($this->canUseWiki() ? McpWikiTools::definitions(!$this->isReadOnly()) : []),
                ...$this->providedDefinitions(),
                [
                    'name' => 'list_capabilities',
                    'description' => 'Lists current MCP capabilities and write policy.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => new \stdClass(),
                        'additionalProperties' => false,
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function toolsCall(array $params): array
    {
        $name = $params['name'] ?? '';
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        if ($name === '') {
            throw new \InvalidArgumentException('Tool name is required');
        }

        $outOfScope = $this->companyOutsideScope((string) $name, $arguments);
        if ($outOfScope !== null) {
            return [
                'content' => [[
                    'type' => 'text',
                    'text' => sprintf(
                        'Company %d is not one of the companies this connection may operate. Use a company_id returned by list_my_companies.',
                        $outOfScope
                    ),
                ]],
                'isError' => true,
            ];
        }

        $isWriteTool = in_array($name, McpBusinessTools::writeToolNames(), true);
        if ($isWriteTool && $this->isReadOnly()) {
            throw new \InvalidArgumentException('Write operations are disabled');
        }
        if ($isWriteTool && !$this->hasWriteScope()) {
            // A tool error (not a JSON-RPC/HTTP error) keeps the MCP session alive.
            return $this->missingWriteScope((string) $name);
        }
        // Every listed Mercado Livre tool is routed here (search_orders/import_orders and the
        // listing writes were listed but fell into "Unknown tool" before).
        if (in_array($name, McpBusinessTools::mercadoLivreToolNames(), true) && $this->businessTools?->canMercadoLivre()) {
            return $this->jsonToolResult($this->businessTools->call((string) $name, $arguments));
        }

        $provider = $this->providerOf((string) $name);
        if ($provider !== null) {
            try {
                // Providers refuse their own mutation tools when the OAuth token lacks mcp:write.
                $content = $provider->call((string) $name, $arguments, !$this->readOnly && $this->hasWriteScope());
            } catch (\InvalidArgumentException $e) {
                return ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
            }

            return [
                'content' => [
                    [
                        'type' => 'text',
                        // A provider that already returns text (Paperclip, find_client: JSON or a sentence) is sent
                        // as it is; encoding it again wrapped the JSON in quotes and escapes.
                        'text' => is_string($content)
                            ? $content
                            : json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ],
                ],
                'isError' => false,
            ];
        }

        if (in_array($name, McpWikiTools::NAMES, true)) {
            // Wiki gateway (app-community#1805): super admin only; writes follow the MCP write policy.
            if (!$this->canUseWiki()) {
                throw new \InvalidArgumentException("Unknown tool: {$name}");
            }
            if (in_array($name, McpWikiTools::WRITE_NAMES, true) && $this->isReadOnly()) {
                throw new \InvalidArgumentException('Write operations are disabled');
            }
        }

        $content = match ($name) {
            'health_check' => [
                'status' => 'ok',
                'server' => self::SERVER_NAME,
                'version' => self::SERVER_VERSION,
                'readOnly' => $this->isReadOnly(),
                'time' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
            ],
            'list_my_companies' => $this->listMyCompanies(),
            'list_query_datasets', 'query_business_data', 'write_business_data',
            'linkedin_status', 'linkedin_create_post', 'linkedin_capabilities', 'linkedin_get_profile',
            'linkedin_list_organizations', 'linkedin_create_organization_post',
            'mercadolivre_status', 'mercadolivre_get_current_user', 'mercadolivre_search_items',
            'mercadolivre_get_item', 'mercadolivre_get_item_description', 'mercadolivre_get_category',
            'mercadolivre_get_order', 'mercadolivre_import_products' => $this->businessTools?->call((string) $name, $arguments)
                ?? throw new \RuntimeException('Business data tools are not configured'),
            'list_capabilities' => $this->discovery(),
            McpWikiTools::SEARCH, McpWikiTools::GET, McpWikiTools::LIST, McpWikiTools::EDIT
                => $this->wikiTools?->call((string) $name, $arguments) ?? throw new \RuntimeException('Wiki tools are not configured'),
            default => (in_array($name, McpBusinessTools::amazonToolNames(), true) && $this->businessTools?->canAmazon())
                || (in_array($name, McpBusinessTools::shopeeToolNames(), true) && $this->businessTools?->canShopee())
                ? $this->businessTools->call((string) $name, $arguments)
                : throw new \InvalidArgumentException("Unknown tool: {$name}"),
        };

        return [
            'content' => [
                [
                    'type' => 'text',
                    'text' => json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ],
            ],
            'isError' => false,
        ];
    }

    /**
     * OAuth bearer requests carry their granted scopes; write tools need mcp:write.
     * First-party session/API-key requests (no OAuth scopes attribute) keep the
     * existing policy: write provider + company permissions in each provider.
     */
    private function hasWriteScope(): bool
    {
        $request = $this->requestStack?->getMainRequest();
        if ($request === null || !$request->attributes->has(self::OAUTH_SCOPES_ATTRIBUTE)) {
            return true;
        }

        $scopes = preg_split('/\\s+/', trim((string) $request->attributes->get(self::OAUTH_SCOPES_ATTRIBUTE))) ?: [];

        return in_array(self::WRITE_SCOPE, $scopes, true);
    }

    /** @return array{content: list<array{type: string, text: string}>, isError: bool} */
    private function jsonToolResult(mixed $content): array
    {
        return [
            'content' => [[
                'type' => 'text',
                'text' => json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]],
            'isError' => false,
        ];
    }

    /** @return array{content: list<array{type: string, text: string}>, isError: bool} */
    private function missingWriteScope(string $tool): array
    {
        return [
            'content' => [[
                'type' => 'text',
                'text' => sprintf(
                    'The tool %s changes data and requires the OAuth scope %s. This connection was authorized for read only (mcp:read). '
                    . 'Reconnect the ControleOnline MCP connector and approve write access (mcp:write), then try again. Read tools keep working.',
                    $tool,
                    self::WRITE_SCOPE
                ),
            ]],
            'isError' => true,
        ];
    }

    /** @return list<array<string, mixed>> tools of the registered providers the current user may call */
    private function providedDefinitions(): array
    {
        $tools = [];
        foreach ($this->toolProviders as $provider) {
            foreach ($provider->definitions(!$this->readOnly) as $tool) {
                $tools[] = $tool;
            }
        }

        return $tools;
    }

    private function providerOf(string $name): ?McpToolProviderInterface
    {
        foreach ($this->toolProviders as $provider) {
            foreach ($provider->definitions(!$this->readOnly) as $tool) {
                if (($tool['name'] ?? null) === $name) {
                    return $provider;
                }
            }
        }

        return null;
    }

    /** @return array{companies: list<array{id: int, name: string, alias: string}>} */
    private function listMyCompanies(): array
    {
        if ($this->companyScopeProvider === null) {
            throw new \RuntimeException('Company scope provider is not configured');
        }

        return ['companies' => $this->companyScopeProvider->listForCurrentUser()];
    }

    /**
     * Central company check of every tools/call (api-platform-mcp#284): a company argument outside
     * list_my_companies (direct links only, locked to the tenant on /mcp/{tenant}) is denied before any
     * tool runs, so no provider (Trello, integrations, api_* catalog, ...) can widen the scope with its own
     * access rule (e.g. the commercial chain of canAccessCompany()).
     *
     * Company arguments: company_id, provider_id (Mercado Livre api_* tools name the seller company so) and
     * destination_company_id, at the top level or inside body/payload. Ids may be integers, numeric strings
     * or /people/{id} IRIs; any other value is denied (fail-closed).
     *
     * @param array<string, mixed> $arguments
     * @return int|null the first company id outside the scope, or null when the call may proceed
     */
    private function companyOutsideScope(string $name, array $arguments): ?int
    {
        // No scope provider wired (monitor-only apps, unit tests): nothing to compare against.
        if ($this->companyScopeProvider === null || in_array($name, self::EXTERNAL_COMPANY_ID_TOOLS, true)) {
            return null;
        }

        $requested = [];
        foreach ([$arguments, $arguments['body'] ?? null, $arguments['payload'] ?? null] as $level) {
            if (!is_array($level)) {
                continue;
            }
            foreach (self::COMPANY_ARGUMENTS as $key) {
                if (!array_key_exists($key, $level) || $level[$key] === null || $level[$key] === '') {
                    continue;
                }
                $requested[] = self::companyId($level[$key]);
            }
        }
        if ($requested === []) {
            return null;
        }

        $allowed = array_map(
            static fn (array $company): int => (int) $company['id'],
            $this->companyScopeProvider->listForCurrentUser()
        );
        foreach ($requested as $id) {
            // An unparseable value (0) is never an operable company.
            if (!in_array($id, $allowed, true)) {
                return $id;
            }
        }

        return null;
    }

    private static function companyId(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('#^(?:/people/)?(\d+)$#', trim($value), $match) === 1) {
            return (int) $match[1];
        }

        return 0;
    }

    /**
     * @return array{resources: list<array<string, mixed>>}
     */
    private function resourcesList(): array
    {
        return [
            'resources' => [
                [
                    'uri' => 'controleonline://mcp/discovery',
                    'name' => 'MCP Discovery',
                    'description' => 'Server discovery document',
                    'mimeType' => 'application/json',
                ],
            ],
        ];
    }

    /**
     * A registered write provider is the explicit capability grant. The package
     * defaults to read-only when no application-specific provider is available.
     */
    private function isReadOnly(): bool
    {
        return $this->readOnly || !$this->businessTools?->canWrite();
    }

    /**
     * The wiki gateway is offered only when configured on the server and to the platform super admin
     * (app-community#1805); other users do not even see the tools.
     */
    private function canUseWiki(): bool
    {
        return $this->wikiTools !== null
            && McpWikiTools::enabled()
            && $this->companyScopeProvider instanceof McpPlatformAdminAwareInterface
            && $this->companyScopeProvider->isUnrestricted();
    }

    /**
     * @return array<string, mixed>
     */
    private function error(mixed $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
    }
}
