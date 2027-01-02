<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Every endpoint of the API as an MCP tool, plus api_list (api-community#549).
 *
 * The tools are built on each tools/list from McpApiCatalogInterface: REST resources of API Platform come in
 * automatically and custom controllers only when allowlisted, so a new endpoint needs no change in the MCP.
 * api_list shows everything that is available, grouped by resource.
 *
 * A call checks the arguments against the tool schema and then runs the endpoint through the API itself
 * (McpApiRequestDispatcher): the API validates the payload, applies the resource security and returns its own
 * errors, which go back to the caller with the HTTP status.
 *
 * Mutations (POST/PUT/PATCH/DELETE) are opt-in and least privilege (Security review of api-community#549): REST
 * mutations exist only when the app enables controleonline.mcp.api_write_enabled (default false); a custom endpoint
 * explicitly allowlisted with write: true in controleonline.mcp.api_custom_tools exists without that global switch,
 * so one reviewed endpoint (e.g. printing Mercado Livre shipping labels) does not expose every REST mutation. Both
 * also need the MCP server allowing writes and, for an OAuth caller, the mcp:write scope. An OAuth token with
 * mcp:read only sees reads, because the sub-request reuses its authentication against the whole API. Each tool
 * carries the MCP annotations readOnlyHint/destructiveHint so consumers (the AI chat) can keep mutations away
 * from the LLM.
 */
class McpApiTools implements McpToolProviderInterface
{
    public const LIST = 'api_list';
    private const PREFIX = 'api_';
    private const MAX_NAME = 64;
    private const ACTIONS = ['POST' => 'create', 'PUT' => 'replace', 'PATCH' => 'update', 'DELETE' => 'delete'];
    private const READ_METHODS = ['GET', 'HEAD'];
    /** OAuth scope that grants the API mutations (mcp:read only reaches the reads). */
    public const WRITE_SCOPE = 'mcp:write';
    private const PAGINATION = [
        'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Page of the collection (starts at 1).'],
        'itemsPerPage' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Items per page.'],
    ];

    /** @var callable(string, string, array<string, mixed>, array<string, mixed>|null): array{status: int, body: mixed} */
    private $dispatch;

    public function __construct(
        private readonly McpApiCatalogInterface $catalog,
        ?McpApiRequestDispatcher $dispatcher = null,
        ?callable $dispatch = null,
        private readonly bool $apiWriteEnabled = false,
        private readonly ?RequestStack $requestStack = null,
    ) {
        $this->dispatch = $dispatch ?? ($dispatcher !== null ? $dispatcher->dispatch(...) : static function (): array {
            throw new \RuntimeException('MCP API dispatcher is not configured');
        });
    }

    public function definitions(bool $writeEnabled): array
    {
        $tools = [[
            'name' => self::LIST,
            'description' => 'Lists every API endpoint available as an MCP tool, grouped by resource (REST resources come in '
                . 'automatically; custom endpoints only when configured). Use it to find the api_* tool to call.',
            'inputSchema' => self::listSchema(),
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false],
        ]];
        foreach ($this->tools($writeEnabled) as $tool) {
            $tools[] = [
                'name' => $tool['name'],
                'description' => $tool['description'],
                'inputSchema' => $tool['inputSchema'],
                'annotations' => $tool['annotations'],
            ];
        }

        return $tools;
    }

    public function call(string $name, array $arguments, bool $writeEnabled): mixed
    {
        $tools = $this->tools($writeEnabled);
        if ($name === self::LIST) {
            return $this->apiList($tools, $arguments);
        }
        $tool = $tools[$name] ?? null;
        if ($tool === null) {
            throw new \InvalidArgumentException("Unknown tool: {$name}");
        }

        $this->validate($tool['inputSchema'], $arguments);
        $operation = $tool['operation'];
        $path = $operation['path'];
        $query = [];
        foreach ($arguments as $argument => $value) {
            if (in_array($argument, $tool['pathParams'], true)) {
                if (in_array((string) $value, ['.', '..'], true)) {
                    throw new \InvalidArgumentException("Argument {$argument} is not a valid identifier.");
                }
                $path = str_replace('{' . $argument . '}', rawurlencode((string) $value), $path);
            } elseif ($argument !== 'body') {
                // "id[]" => [1, 2] is sent as id[]=1&id[]=2 (PHP query arrays carry the brackets themselves).
                $query[is_array($value) && str_ends_with((string) $argument, '[]') ? substr((string) $argument, 0, -2) : $argument] = $value;
            }
        }
        $body = isset($arguments['body']) && is_array($arguments['body']) ? $arguments['body'] : null;
        if ($body === null && in_array($operation['method'], ['POST', 'PUT', 'PATCH'], true)) {
            $body = [];
        }

        $response = ($this->dispatch)($operation['method'], $path, $query, $body);
        $status = (int) ($response['status'] ?? 500);
        if ($status >= 400) {
            // The API's own error (validation, access denied, not found...) with its status.
            throw new \InvalidArgumentException((string) json_encode(
                ['status' => $status, 'error' => $response['body'] ?? null],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ));
        }

        return ['status' => $status, 'data' => $response['body'] ?? null];
    }

    /**
     * Tools of the catalog the caller may use now, keyed by name.
     *
     * @return array<string, array{name: string, description: string, inputSchema: array<string, mixed>, pathParams: list<string>, operation: array<string, mixed>}>
     */
    private function tools(bool $writeEnabled): array
    {
        $callerMayWrite = $writeEnabled && $this->callerMayWrite();
        $operations = array_values(array_filter(
            $this->catalog->operations(),
            fn (array $operation): bool => in_array($operation['method'], self::READ_METHODS, true)
                || ($callerMayWrite && ($this->apiWriteEnabled
                    || (($operation['kind'] ?? null) === 'custom' && ($operation['write'] ?? false) === true)))
        ));
        // Stable names: the same endpoint keeps its tool name whatever the order of the metadata.
        usort($operations, static fn (array $a, array $b): int => [$a['resource'], $a['path'], $a['method']] <=> [$b['resource'], $b['path'], $b['method']]);

        $tools = [];
        foreach ($operations as $operation) {
            $name = $this->uniqueName($operation, $tools);
            preg_match_all('/\{([^}]+)\}/', $operation['path'], $matches);
            $pathParams = array_values(array_unique($matches[1]));
            $tools[$name] = [
                'name' => $name,
                'description' => self::description($operation),
                'inputSchema' => self::inputSchema($operation, $pathParams),
                'pathParams' => $pathParams,
                'operation' => $operation,
                'annotations' => [
                    'readOnlyHint' => in_array($operation['method'], self::READ_METHODS, true),
                    'destructiveHint' => $operation['method'] === 'DELETE',
                ],
            ];
        }

        return $tools;
    }

    /**
     * An OAuth access token (oauth_scopes set on the /mcp request by OAuthTenantRequestListener) writes only with
     * the mcp:write scope. Other callers (API-TOKEN, session) are already authenticated for the whole API.
     */
    private function callerMayWrite(): bool
    {
        $main = $this->requestStack?->getMainRequest();
        if ($main === null || (!$main->attributes->has('oauth_scopes') && !$main->attributes->has('oauth_user_id'))) {
            return true;
        }
        $scopes = preg_split('/\s+/', trim((string) $main->attributes->get('oauth_scopes', ''))) ?: [];

        return in_array(self::WRITE_SCOPE, $scopes, true);
    }

    /**
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $taken
     */
    private function uniqueName(array $operation, array $taken): string
    {
        $configured = is_string($operation['name'] ?? null) ? self::slug($operation['name']) : '';
        $resource = self::slug(preg_replace('/(?<!^)[A-Z]/', '_$0', (string) $operation['resource']) ?? '');
        $action = $operation['method'] === 'GET'
            ? ($operation['collection'] ? 'list' : 'get')
            : (self::ACTIONS[$operation['method']] ?? strtolower((string) $operation['method']));
        $route = self::slug(preg_replace('/\{[^}]+\}/', '', (string) $operation['path']) ?? '');

        $candidates = $configured !== ''
            ? [$configured]
            : ($operation['kind'] === 'custom'
                ? [self::PREFIX . $resource . '_' . $action . '_' . $route]
                : [self::PREFIX . $resource . '_' . $action, self::PREFIX . $resource . '_' . $action . '_' . $route]);
        foreach ($candidates as $candidate) {
            if (strlen($candidate) <= self::MAX_NAME && !isset($taken[$candidate]) && $candidate !== self::LIST) {
                return $candidate;
            }
        }
        $hash = substr(sha1($operation['method'] . ' ' . $operation['path']), 0, 8);

        return substr($candidates[0], 0, self::MAX_NAME - 9) . '_' . $hash;
    }

    /** @param array<string, mixed> $operation */
    private static function description(array $operation): string
    {
        $text = $operation['method'] . ' ' . $operation['path'] . ' (' . $operation['resource']
            . ($operation['kind'] === 'custom' ? ', custom endpoint' : '') . ').';
        if (trim((string) $operation['description']) !== '') {
            $text .= ' ' . trim((string) $operation['description']);
        } elseif ($operation['kind'] === 'rest') {
            $text .= ' ' . match (true) {
                $operation['method'] === 'GET' && $operation['collection'] => "Lists {$operation['resource']} records (paginated, with the filters below).",
                $operation['method'] === 'GET' => "Reads one {$operation['resource']} record.",
                $operation['method'] === 'POST' => "Creates a {$operation['resource']} record.",
                $operation['method'] === 'PUT' => "Replaces a {$operation['resource']} record.",
                $operation['method'] === 'PATCH' => "Updates fields of a {$operation['resource']} record.",
                $operation['method'] === 'DELETE' => "Deletes a {$operation['resource']} record.",
                default => '',
            };
        }

        return trim($text);
    }

    /**
     * @param array<string, mixed> $operation
     * @param list<string> $pathParams
     * @return array<string, mixed>
     */
    private static function inputSchema(array $operation, array $pathParams): array
    {
        $properties = [];
        foreach ($pathParams as $param) {
            $properties[$param] = ['type' => 'string', 'description' => "Value of {{$param}} in {$operation['path']}."];
        }
        foreach ((array) $operation['query'] as $param => $schema) {
            if (is_string($param) && !isset($properties[$param]) && is_array($schema)) {
                $properties[$param] = $schema;
            }
        }
        if ($operation['kind'] === 'rest' && $operation['method'] === 'GET' && $operation['collection']) {
            $properties += self::PAGINATION;
        }
        $required = $pathParams;
        foreach ((array) ($operation['required'] ?? []) as $param) {
            if (is_string($param) && isset($properties[$param]) && !in_array($param, $required, true)) {
                $required[] = $param;
            }
        }
        if (is_array($operation['body'])) {
            $properties['body'] = $operation['body'];
            if (($operation['kind'] === 'rest' && in_array($operation['method'], ['POST', 'PUT'], true))
                || !empty($operation['body']['required'])) {
                $required[] = 'body';
            }
        }

        $schema = [
            'type' => 'object',
            'properties' => $properties === [] ? new \stdClass() : $properties,
            'additionalProperties' => false,
        ];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * Rejects unknown, missing and wrongly typed arguments before the API is called.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $arguments
     */
    private function validate(array $schema, array $arguments): void
    {
        $properties = is_array($schema['properties']) ? $schema['properties'] : [];
        foreach ($arguments as $argument => $value) {
            if (!array_key_exists((string) $argument, $properties)) {
                $accepted = array_keys($properties);
                throw new \InvalidArgumentException("Unknown argument {$argument}. Accepted: "
                    . ($accepted === [] ? 'none' : implode(', ', $accepted)) . '.');
            }
            $this->checkType((string) $argument, $value, $properties[$argument]);
        }
        foreach ($schema['required'] ?? [] as $required) {
            if (!array_key_exists($required, $arguments) || $arguments[$required] === null || $arguments[$required] === '') {
                throw new \InvalidArgumentException("Argument {$required} is required.");
            }
        }
    }

    /** @param array<string, mixed> $schema */
    private function checkType(string $argument, mixed $value, array $schema): void
    {
        $this->checkValue($argument, $value, $schema);
    }

    /**
     * Type/enum/minimum of one value, recursing into array items and object properties so a custom endpoint's
     * declared body (required fields, item types, additionalProperties: false) is enforced before the API call.
     *
     * @param array<string, mixed> $schema
     */
    private function checkValue(string $argument, mixed $value, array $schema): void
    {
        $type = $schema['type'] ?? null;
        $valid = match ($type) {
            'string' => is_string($value) || is_int($value) || is_float($value),
            'integer' => is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1),
            'number' => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)),
            'boolean' => is_bool($value) || in_array($value, ['true', 'false', '1', '0', 1, 0], true),
            'array' => is_array($value) && array_is_list($value) && self::scalars($value),
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            default => true,
        };
        if (!$valid) {
            throw new \InvalidArgumentException("Argument {$argument} must be of type {$type}.");
        }
        if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            throw new \InvalidArgumentException("Argument {$argument} must be one of: " . implode(', ', $schema['enum']) . '.');
        }
        if (isset($schema['minimum']) && is_numeric($value) && $value < $schema['minimum']) {
            throw new \InvalidArgumentException("Argument {$argument} must be at least {$schema['minimum']}.");
        }
        if ($type === 'array' && is_array($value) && is_array($schema['items'] ?? null)) {
            foreach ($value as $index => $item) {
                $this->checkValue("{$argument}[{$index}]", $item, $schema['items']);
            }
        }
        if ($type === 'object' && is_array($value)) {
            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            foreach ((array) ($schema['required'] ?? []) as $field) {
                if (is_string($field) && (!array_key_exists($field, $value) || $value[$field] === null || $value[$field] === '')) {
                    throw new \InvalidArgumentException("Argument {$argument}.{$field} is required.");
                }
            }
            foreach ($value as $field => $fieldValue) {
                if (isset($properties[$field]) && is_array($properties[$field])) {
                    $this->checkValue("{$argument}.{$field}", $fieldValue, $properties[$field]);
                } elseif (($schema['additionalProperties'] ?? null) === false && $properties !== []) {
                    throw new \InvalidArgumentException(
                        "Unknown argument {$argument}.{$field}. Accepted: " . implode(', ', array_keys($properties)) . '.'
                    );
                }
            }
        }
    }

    /** @param list<mixed> $values */
    private static function scalars(array $values): bool
    {
        foreach ($values as $value) {
            if (!is_scalar($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, array<string, mixed>> $tools
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function apiList(array $tools, array $arguments): array
    {
        $this->validate(self::listSchema(), $arguments);
        $filter = strtolower(trim((string) ($arguments['resource'] ?? '')));
        $kind = $arguments['kind'] ?? null;

        $resources = [];
        foreach ($tools as $tool) {
            $operation = $tool['operation'];
            if (($filter !== '' && strtolower((string) $operation['resource']) !== $filter) || ($kind !== null && $operation['kind'] !== $kind)) {
                continue;
            }
            $resources[$operation['resource']][] = [
                'tool' => $tool['name'],
                'method' => $operation['method'],
                'path' => $operation['path'],
                'kind' => $operation['kind'],
                'description' => $tool['description'],
            ];
        }
        ksort($resources);

        $list = [];
        $total = 0;
        foreach ($resources as $resource => $operations) {
            $total += count($operations);
            $list[] = ['resource' => $resource, 'operations' => $operations];
        }

        return [
            'total' => $total,
            'resources' => $list,
            'usage' => 'Call the tool by name. Path parameters ({id}) and query filters are top-level arguments; '
                . 'the JSON payload of create/update goes in "body". Errors come back as returned by the API.',
        ];
    }

    /** @return array<string, mixed> */
    private static function listSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'resource' => ['type' => 'string', 'description' => 'Optional resource name to show only its endpoints, e.g. People.'],
                'kind' => ['type' => 'string', 'enum' => ['rest', 'custom']],
            ],
            'additionalProperties' => false,
        ];
    }

    private static function slug(string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($value)), '_');
    }
}
