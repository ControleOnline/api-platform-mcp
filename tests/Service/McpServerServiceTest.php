<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\McpServerService;
use ControleOnline\Service\McpCompanyScopeProviderInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class McpServerServiceTest extends TestCase
{
    private McpServerService $service;

    protected function setUp(): void
    {
        $this->service = new McpServerService(true);
    }

    public function testDiscoveryContainsEndpoint(): void
    {
        $d = $this->service->discovery();
        $this->assertSame('/mcp', $d['endpoint']);
        $this->assertTrue($d['readOnly']);
        $this->assertSame('controleonline-mcp', $d['name']);
    }

    public function testInitialize(): void
    {
        $response = (new McpServerService(true, null, new \ControleOnline\Service\McpBusinessTools()))->handle([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2024-11-05'],
        ]);
        $this->assertArrayHasKey('result', $response);
        $this->assertSame('controleonline-mcp', $response['result']['serverInfo']['name']);
    }

    public function testToolsList(): void
    {
        // Business data tools are listed only where the app wires McpBusinessTools (a monitor-only app passes null).
        $bare = array_column($this->service->handle([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
        ])['result']['tools'], 'name');
        $this->assertContains('health_check', $bare);
        $this->assertContains('list_capabilities', $bare);
        $this->assertContains('list_my_companies', $bare);
        $this->assertNotContains('query_business_data', $bare);

        $response = (new McpServerService(true, null, new \ControleOnline\Service\McpBusinessTools()))->handle([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
        ]);
        $this->assertArrayHasKey('result', $response);
        $names = array_column($response['result']['tools'], 'name');
        $this->assertContains('health_check', $names);
        $this->assertContains('list_capabilities', $names);
        $this->assertContains('list_my_companies', $names);
        $this->assertContains('list_query_datasets', $names);
        $this->assertContains('query_business_data', $names);
    }

    public function testWriteToolsRequireARegisteredProviderAndNonReadOnlyMode(): void
    {
        $writeProvider = new class implements \ControleOnline\Service\McpWriteOperationProviderInterface {
            public function write(string $operation, array $arguments): array
            {
                return ['operation' => $operation, 'company_id' => $arguments['company_id']];
            }
        };
        $tools = new \ControleOnline\Service\McpBusinessTools(null, $writeProvider);

        $readOnlyService = new McpServerService(true, null, $tools);
        $readOnlyNames = array_column($readOnlyService->handle([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
        ])['result']['tools'], 'name');
        $this->assertNotContains('write_business_data', $readOnlyNames);
        $this->assertTrue($readOnlyService->discovery()['readOnly']);

        $writableService = new McpServerService(false, null, $tools);
        $writableNames = array_column($writableService->handle([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list',
        ])['result']['tools'], 'name');
        $this->assertContains('write_business_data', $writableNames);
        $this->assertFalse($writableService->discovery()['readOnly']);
    }

    public function testListMyCompaniesReturnsOnlyProviderProjection(): void
    {
        $scopeProvider = new class implements McpCompanyScopeProviderInterface {
            public function listForCurrentUser(): array
            {
                return [['id' => 12, 'name' => 'Empresa A', 'alias' => 'empresa-a']];
            }
        };
        $service = new McpServerService(true, $scopeProvider);

        $response = $service->handle([
            'jsonrpc' => '2.0',
            'id' => 6,
            'method' => 'tools/call',
            'params' => ['name' => 'list_my_companies', 'arguments' => []],
        ]);

        $this->assertArrayHasKey('result', $response);
        $payload = json_decode($response['result']['content'][0]['text'], true);
        $this->assertSame([
            'companies' => [['id' => 12, 'name' => 'Empresa A', 'alias' => 'empresa-a']],
        ], $payload);
        $this->assertStringNotContainsString('document', strtolower($response['result']['content'][0]['text']));
    }

    public function testInternalErrorsDoNotExposeTenantOrDataDetails(): void
    {
        $scopeProvider = new class implements McpCompanyScopeProviderInterface {
            public function listForCurrentUser(): array
            {
                throw new \RuntimeException('tenant-db-password-and-document');
            }
        };

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with('MCP request failed', self::callback(static function (array $context): bool {
                self::assertSame('tools/call', $context['method']);
                self::assertSame('list_my_companies', $context['tool']);
                self::assertSame(\RuntimeException::class, $context['exception_class']);
                self::assertArrayNotHasKey('exception_message', $context);
                return true;
            }));
        $response = (new McpServerService(true, $scopeProvider, null, $logger))->handle([
            'jsonrpc' => '2.0',
            'id' => 7,
            'method' => 'tools/call',
            'params' => ['name' => 'list_my_companies', 'arguments' => []],
        ]);

        $this->assertSame('Internal server error', $response['error']['message']);
        $this->assertStringNotContainsString('tenant-db-password-and-document', json_encode($response));
    }

    public function testBusinessQueryUsesOnlyValidatedFiltersAndSanitizedProviderRows(): void
    {
        $queryProvider = new class implements \ControleOnline\Service\McpReadQueryProviderInterface {
            public array $received = [];

            public function getDatasets(): array
            {
                return [['name' => 'sales', 'description' => 'Sales orders']];
            }

            public function query(string $dataset, array $filters): array
            {
                $this->received = [$dataset, $filters];

                if ($filters['aggregate'] ?? false) {
                    return [['count' => 10, 'total' => 2000.0]];
                }

                return [['id' => 4, 'date' => '2026-10-02T10:00:00-03:00', 'total' => 125.5, 'type' => 'sale']];
            }
        };
        $service = new McpServerService(true, null, new \ControleOnline\Service\McpBusinessTools($queryProvider));

        $response = $service->handle([
            'jsonrpc' => '2.0',
            'id' => 8,
            'method' => 'tools/call',
            'params' => [
                'name' => 'query_business_data',
                'arguments' => ['dataset' => 'sales', 'from' => '2026-10-02', 'company_id' => 12, 'company_role' => 'customer', 'record_id' => 73230, 'limit' => 25, 'offset' => 50],
            ],
        ]);

        $data = json_decode($response['result']['content'][0]['text'], true);
        self::assertSame('sales', $queryProvider->received[0]);
        self::assertSame(12, $queryProvider->received[1]['company_id']);
        self::assertSame(25, $queryProvider->received[1]['limit']);
        self::assertSame(73230, $queryProvider->received[1]['record_id']);
        self::assertSame(50, $queryProvider->received[1]['offset']);
        self::assertSame(125.5, $data['rows'][0]['total']);
        self::assertFalse($data['has_more']);
        self::assertArrayNotHasKey('document', $data['rows'][0]);

        $summary = $service->handle([
            'jsonrpc' => '2.0',
            'id' => 10,
            'method' => 'tools/call',
            'params' => [
                'name' => 'query_business_data',
                'arguments' => ['dataset' => 'sales', 'from' => '2026-10-02', 'to' => '2026-10-02', 'aggregate' => true],
            ],
        ]);
        $summaryData = json_decode($summary['result']['content'][0]['text'], true);
        self::assertSame(['count' => 10, 'total' => 2000], $summaryData['summary']);

        $inventory = $service->handle([
            'jsonrpc' => '2.0',
            'id' => 11,
            'method' => 'tools/call',
            'params' => [
                'name' => 'query_business_data',
                'arguments' => ['dataset' => 'inventory', 'company_id' => 12, 'limit' => 20],
            ],
        ]);
        self::assertArrayHasKey('result', $inventory, json_encode($inventory) ?: 'missing result');
        self::assertSame('inventory', $queryProvider->received[0]);
        self::assertSame(12, $queryProvider->received[1]['company_id']);
        self::assertSame(20, $queryProvider->received[1]['limit']);

        $wallets = $service->handle([
            'jsonrpc' => '2.0',
            'id' => 12,
            'method' => 'tools/call',
            'params' => [
                'name' => 'query_business_data',
                'arguments' => ['dataset' => 'wallets', 'company_id' => 12, 'limit' => 20],
            ],
        ]);
        self::assertArrayHasKey('result', $wallets, json_encode($wallets) ?: 'missing result');
        self::assertSame('wallets', $queryProvider->received[0]);
        self::assertSame(12, $queryProvider->received[1]['company_id']);
        self::assertSame(20, $queryProvider->received[1]['limit']);

        $orders = $service->handle([
            'jsonrpc' => '2.0',
            'id' => 13,
            'method' => 'tools/call',
            'params' => [
                'name' => 'query_business_data',
                'arguments' => ['dataset' => 'orders', 'from' => '2026-10-02', 'to' => '2026-10-02', 'company_id' => 12],
            ],
        ]);
        self::assertArrayHasKey('result', $orders, json_encode($orders) ?: 'missing result');
        self::assertSame('orders', $queryProvider->received[0]);
        self::assertSame(12, $queryProvider->received[1]['company_id']);

        foreach (['employees', 'clients', 'suppliers', 'salespeople', 'commissions', 'configs', 'devices', 'displays'] as $index => $dataset) {
            $response = $service->handle([
                'jsonrpc' => '2.0',
                'id' => 20 + $index,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'query_business_data',
                    'arguments' => ['dataset' => $dataset, 'company_id' => 12],
                ],
            ]);
            self::assertArrayHasKey('result', $response, json_encode($response) ?: 'missing result');
            self::assertSame($dataset, $queryProvider->received[0]);
        }

        $productionQueue = $service->handle([
            'jsonrpc' => '2.0',
            'id' => 30,
            'method' => 'tools/call',
            'params' => [
                'name' => 'query_business_data',
                'arguments' => ['dataset' => 'production_queue', 'from' => '2026-10-01', 'to' => '2026-10-02', 'company_id' => 12],
            ],
        ]);
        self::assertArrayHasKey('result', $productionQueue, json_encode($productionQueue) ?: 'missing result');
        self::assertSame('production_queue', $queryProvider->received[0]);
        self::assertSame('2026-10-01', $queryProvider->received[1]['from']);
    }

    public function testBusinessQueryRejectsUnboundedOrUnknownArguments(): void
    {
        $response = (new McpServerService(true, null, new \ControleOnline\Service\McpBusinessTools()))->handle([
            'jsonrpc' => '2.0',
            'id' => 9,
            'method' => 'tools/call',
            'params' => [
                'name' => 'query_business_data',
                'arguments' => ['dataset' => 'arbitrary', 'sql' => 'SELECT * FROM users'],
            ],
        ]);

        self::assertSame(-32601, $response['error']['code']);
        self::assertStringNotContainsString('SELECT', $response['error']['message']);
    }

    public function testToolsCallHealthCheck(): void
    {
        $response = $this->service->handle([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'health_check', 'arguments' => []],
        ]);
        $this->assertArrayHasKey('result', $response);
        $this->assertFalse($response['result']['isError']);
        $this->assertStringContainsString('ok', $response['result']['content'][0]['text']);
    }

    public function testMutationToolRejected(): void
    {
        $response = $this->service->handle([
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => ['name' => 'write_business_data', 'arguments' => []],
        ]);
        $this->assertArrayHasKey('error', $response);
        $this->assertStringContainsString('disabled', $response['error']['message']);
    }

    public function testUnknownMethod(): void
    {
        $response = $this->service->handle([
            'jsonrpc' => '2.0',
            'id' => 5,
            'method' => 'foo/bar',
        ]);
        $this->assertArrayHasKey('error', $response);
        $this->assertSame(-32601, $response['error']['code']);
    }

    public function testLinkedInToolsAppearWhenProviderIsRegistered(): void
    {
        $linkedIn = new class implements \ControleOnline\Service\McpLinkedInProviderInterface {
            public function getStatus(int $companyId): array
            {
                return ['connected' => true, 'company_id' => $companyId];
            }

            public function createPost(int $companyId, string $text): array
            {
                return ['success' => true, 'post_id' => 'urn:li:share:1', 'company_id' => $companyId, 'text' => $text];
            }
            public function getProfile(int $companyId): array { return ['company_id' => $companyId]; }
            public function listOrganizations(int $companyId): array { return ['company_id' => $companyId]; }
            public function createOrganizationPost(int $companyId, string $organizationUrn, string $text): array { return ['company_id' => $companyId]; }
            public function getCapabilities(int $companyId): array { return ['company_id' => $companyId]; }
        };
        $tools = new \ControleOnline\Service\McpBusinessTools(
            writeProvider: $this->createStub(\ControleOnline\Service\McpWriteOperationProviderInterface::class),
            linkedInProvider: $linkedIn,
        );
        $service = new McpServerService(false, null, $tools);
        $names = array_column($service->handle([
            'jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/list',
        ])['result']['tools'], 'name');
        $this->assertContains('linkedin_status', $names);
        $this->assertContains('linkedin_create_post', $names);

        $status = $service->handle([
            'jsonrpc' => '2.0',
            'id' => 10,
            'method' => 'tools/call',
            'params' => ['name' => 'linkedin_status', 'arguments' => ['company_id' => 1]],
        ]);
        $this->assertArrayHasKey('result', $status);
        $payload = json_decode($status['result']['content'][0]['text'], true);
        $this->assertTrue($payload['connected']);
    }

    public function testBothIntegrationsPreserveScopedQueryContractAndReadOnlyPolicy(): void
    {
        $tools = new \ControleOnline\Service\McpBusinessTools(
            linkedInProvider: $this->createStub(\ControleOnline\Service\McpLinkedInProviderInterface::class),
            mercadoLivreProvider: $this->createStub(\ControleOnline\Service\McpMercadoLivreProviderInterface::class),
        );
        $service = new McpServerService(true, null, $tools);
        $listed = $service->handle(['jsonrpc' => '2.0', 'id' => 30, 'method' => 'tools/list']);
        $definitions = array_column($listed['result']['tools'], null, 'name');
        self::assertArrayHasKey('linkedin_status', $definitions);
        self::assertArrayHasKey('mercadolivre_status', $definitions);
        self::assertArrayHasKey('record_id', $definitions['query_business_data']['inputSchema']['properties']);
        self::assertArrayHasKey('offset', $definitions['query_business_data']['inputSchema']['properties']);
        foreach (['write_business_data', 'linkedin_create_post', 'linkedin_create_organization_post', 'mercadolivre_import_products'] as $name) {
            self::assertArrayNotHasKey($name, $definitions);
            $response = $service->handle([
                'jsonrpc' => '2.0', 'id' => 31, 'method' => 'tools/call',
                'params' => ['name' => $name, 'arguments' => ['company_id' => 3]],
            ]);
            self::assertSame('Write operations are disabled', $response['error']['message']);
        }
    }

    public function testMercadoLivreToolsAreRegisteredAndProviderIsCalled(): void
    {
        $provider = new class implements \ControleOnline\Service\McpMercadoLivreProviderInterface {
            public function getStatus(int $companyId): array { return ['company_id' => $companyId, 'connected' => true]; }
            public function getCurrentUser(int $companyId): array { return ['company_id' => $companyId, 'id' => 'seller-1']; }
            public function searchItems(int $companyId, int $offset = 0, int $limit = 50): array { return ['company_id' => $companyId, 'results' => ['MLB123']]; }
            public function getItem(int $companyId, string $itemId): array { return ['company_id' => $companyId, 'id' => $itemId]; }
            public function getItemDescription(int $companyId, string $itemId): array { return ['company_id' => $companyId, 'item_id' => $itemId]; }
            public function getCategory(int $companyId, string $categoryId): array { return ['company_id' => $companyId, 'id' => $categoryId]; }
            public function getOrder(int $companyId, string $orderId): array { return ['company_id' => $companyId, 'id' => $orderId]; }
            public function searchOrders(int $companyId, int $offset = 0, int $limit = 50, ?string $status = null): array { return ['company_id' => $companyId, 'results' => []]; }
            public function importOrders(int $companyId, int $limit = 20, ?string $status = null): array { return ['company_id' => $companyId, 'imported' => 0]; }
            public function importProducts(int $companyId, int $showcaseId, int $limit = 50): array { return ['company_id' => $companyId, 'showcase_id' => $showcaseId]; }
            public function getCategoryAttributes(int $companyId, string $categoryId): array { return []; }
            public function createItem(int $companyId, array $item, bool $validateOnly = false, bool $pauseAfterCreate = true): array { return []; }
            public function updateItem(int $companyId, string $itemId, array $fields): array { return []; }
            public function updateItemDescription(int $companyId, string $itemId, string $plainText): array { return []; }
            public function updateItemStatus(int $companyId, string $itemId, string $status): array { return []; }
            public function syncItem(int $companyId, string $itemId): array { return []; }
            public function getItemClips(int $companyId, string $itemId): array { return []; }
            public function uploadItemClip(int $companyId, string $itemId, string $filename, string $content, ?string $siteId = null): array { return []; }
        };
        $tools = new \ControleOnline\Service\McpBusinessTools(mercadoLivreProvider: $provider);
        $service = new McpServerService(true, null, $tools);
        $listed = $service->handle(['jsonrpc' => '2.0', 'id' => 20, 'method' => 'tools/list']);
        $names = array_column($listed['result']['tools'], 'name');
        self::assertContains('mercadolivre_status', $names);
        self::assertContains('mercadolivre_get_item', $names);
        self::assertNotContains('mercadolivre_import_products', $names);

        $response = $service->handle([
            'jsonrpc' => '2.0', 'id' => 21, 'method' => 'tools/call',
            'params' => ['name' => 'mercadolivre_status', 'arguments' => ['company_id' => 42]],
        ]);
        self::assertArrayHasKey('result', $response);
        self::assertSame(['company_id' => 42, 'connected' => true], json_decode($response['result']['content'][0]['text'], true));
    }

    /**
     * api-platform-mcp#284: every tools/call is checked against list_my_companies before the tool runs, so a
     * provider with its own wider access rule (Trello canAccessCompany() includes the commercial chain; the
     * integration providers ignore the /mcp/{tenant} lock) cannot reach a company outside the scope.
     */
    public function testCompanyOutsideTheScopeIsDeniedBeforeAnyProviderRuns(): void
    {
        $provider = self::recordingProvider();
        $service = new McpServerService(false, self::scopeOf([1]), toolProviders: [$provider]);

        foreach ([
            ['company_id' => 1814],
            ['company_id' => '1814'],
            ['company_id' => '/people/1814'],
            ['company_id' => 'abc'],
            ['body' => ['provider_id' => 1814]],
            ['company_id' => 1, 'payload' => ['destination_company_id' => 1814]],
        ] as $arguments) {
            $result = self::callTool($service, 'trello_status', $arguments)['result'];
            self::assertTrue($result['isError'], json_encode($arguments));
            self::assertStringContainsString('list_my_companies', $result['content'][0]['text']);
        }
        self::assertSame([], $provider->calls, 'the provider never runs for a company outside the scope');

        $allowed = self::callTool($service, 'trello_status', ['company_id' => 1, 'body' => ['provider_id' => '/people/1']])['result'];
        self::assertFalse($allowed['isError']);
        self::assertCount(1, $provider->calls);
    }

    public function testTenantScopeWithoutCompaniesDeniesEveryCompanyArgument(): void
    {
        // Unresolvable tenant => empty scope (PeopleRoleCompanyScopeProvider fails closed) => no company is operable.
        $provider = self::recordingProvider();
        $service = new McpServerService(false, self::scopeOf([]), toolProviders: [$provider]);

        self::assertTrue(self::callTool($service, 'trello_status', ['company_id' => 1])['result']['isError']);
        self::assertSame([], $provider->calls);
    }

    public function testToolsWithoutCompanyArgumentsAndC3poMonitorIdsAreNotScoped(): void
    {
        $provider = self::recordingProvider(['trello_status', 'c3po_services']);
        $service = new McpServerService(false, self::scopeOf([1]), toolProviders: [$provider]);

        self::assertFalse(self::callTool($service, 'trello_status', ['board_id' => 'abc'])['result']['isError']);
        // C3PO company_id is a monitor id of the external C3PO service, not a ControleOnline company.
        self::assertFalse(self::callTool($service, 'c3po_services', ['company_id' => 3])['result']['isError']);
        self::assertCount(2, $provider->calls);
    }

    public function testWithoutScopeProviderTheCallKeepsTheProviderOwnCheck(): void
    {
        $provider = self::recordingProvider();
        $service = new McpServerService(false, toolProviders: [$provider]);

        self::assertFalse(self::callTool($service, 'trello_status', ['company_id' => 1814])['result']['isError']);
        self::assertCount(1, $provider->calls);
    }

    /** @param list<int> $ids */
    private static function scopeOf(array $ids): McpCompanyScopeProviderInterface
    {
        return new class ($ids) implements McpCompanyScopeProviderInterface {
            /** @param list<int> $ids */
            public function __construct(private readonly array $ids)
            {
            }

            public function listForCurrentUser(): array
            {
                return array_map(static fn (int $id): array => ['id' => $id, 'name' => 'Company ' . $id, 'alias' => ''], $this->ids);
            }
        };
    }

    /** @param list<string> $names */
    private static function recordingProvider(array $names = ['trello_status']): object
    {
        return new class ($names) implements \ControleOnline\Service\McpToolProviderInterface {
            /** @var list<array{string, array<string, mixed>}> */
            public array $calls = [];

            /** @param list<string> $names */
            public function __construct(private readonly array $names)
            {
            }

            public function definitions(bool $writeEnabled): array
            {
                return array_map(static fn (string $name): array => [
                    'name' => $name, 'description' => $name, 'inputSchema' => ['type' => 'object'],
                ], $this->names);
            }

            public function call(string $name, array $arguments, bool $writeEnabled): mixed
            {
                $this->calls[] = [$name, $arguments];

                return ['ok' => true];
            }
        };
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private static function callTool(McpServerService $service, string $name, array $arguments): array
    {
        return $service->handle([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ]);
    }
}
