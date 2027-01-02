<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Mcp\Tests\Service\Fixtures\GetCollection;
use ControleOnline\Mcp\Tests\Service\Fixtures\Operation;
use ControleOnline\Service\ApiPlatformMcpApiCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Catalog of the API endpoints from the API Platform metadata (api-community#549): REST automatically, custom
 * controllers only when allowlisted, internal and forbidden endpoints left out.
 */
final class ApiPlatformMcpApiCatalogTest extends TestCase
{
    private const PEOPLE = 'ControleOnline\\Entity\\People';
    private const SECRET = 'ControleOnline\\Entity\\Secret';

    /** @param array<string, array<string, mixed>> $customTools */
    private function catalog(array $customTools = [], ?object $accessChecker = null): ApiPlatformMcpApiCatalog
    {
        $operations = [
            self::PEOPLE => [
                new GetCollection('GET', '/people{._format}', 'People', filters: ['people.search']),
                new Operation('GET', '/people/{id}{._format}', 'People', description: 'One person.'),
                new Operation('POST', '/people{._format}', 'People'),
                new GetCollection('GET', '/people/companies/my{._format}', 'People', controller: 'ControleOnline\\Controller\\GetMyCompaniesAction'),
                new Operation('POST', '/create-account{._format}', 'People', controller: 'ControleOnline\\Controller\\CreateAccountAction'),
                new Operation('GET', '/people/hidden', 'People', openapi: false),
                new Operation('GET', '/people/internal', 'People', extra: ['mcp' => false]),
                new Operation('GET', '/people/admin', 'People', security: "is_granted('ROLE_SUPER')"),
                new Operation('GET', '/people/{id}/owner', 'People', security: 'object.owner == user'),
                new Operation('GET', '/people/gone', 'People', controller: 'api_platform.action.not_exposed'),
            ],
            self::SECRET => [new GetCollection('GET', '/secrets', 'Secret')],
            'ControleOnline\\Entity\\Token' => [new Operation('POST', '/oauth/token', 'Token')],
        ];
        $names = new class (array_keys($operations)) {
            /** @param list<string> $classes */
            public function __construct(private readonly array $classes)
            {
            }

            /** @return list<string> */
            public function create(): array
            {
                return $this->classes;
            }
        };
        $metadata = new class ($operations) {
            /** @param array<string, list<object>> $operations */
            public function __construct(private readonly array $operations)
            {
            }

            /** @return list<object> */
            public function create(string $class): array
            {
                $operations = $this->operations[$class];

                return [new class ($operations) {
                    /** @param list<object> $operations */
                    public function __construct(private readonly array $operations)
                    {
                    }

                    /** @return list<object> */
                    public function getOperations(): array
                    {
                        return $this->operations;
                    }
                }];
            }
        };
        $filters = new class {
            public function get(string $id): object
            {
                return new class {
                    /** @return array<string, array<string, mixed>> */
                    public function getDescription(string $resourceClass): array
                    {
                        return [
                            'name' => ['property' => 'name', 'type' => 'string', 'required' => false, 'description' => 'Name contains'],
                            'id[]' => ['property' => 'id', 'type' => 'int', 'required' => false, 'is_collection' => true],
                            'active' => ['property' => 'active', 'type' => 'bool', 'required' => false],
                        ];
                    }
                };
            }

            public function has(string $id): bool
            {
                return $id === 'people.search';
            }
        };

        return new ApiPlatformMcpApiCatalog($names, $metadata, $filters, $accessChecker, null, $customTools,
            ['/oauth', '/mcp'], ['Secret']);
    }

    /** @return array<string, array<string, mixed>> */
    private static function byRoute(ApiPlatformMcpApiCatalog $catalog): array
    {
        $routes = [];
        foreach ($catalog->operations() as $operation) {
            $routes[$operation['method'] . ' ' . $operation['path']] = $operation;
        }

        return $routes;
    }

    public function testRestOperationsAreListedAutomatically(): void
    {
        $routes = self::byRoute($this->catalog());

        self::assertSame(['GET /people', 'GET /people/{id}', 'POST /people', 'GET /people/admin', 'GET /people/{id}/owner'], array_keys($routes));
        self::assertTrue($routes['GET /people']['collection']);
        self::assertSame('rest', $routes['GET /people']['kind']);
        self::assertSame('One person.', $routes['GET /people/{id}']['description']);
        self::assertSame('object', $routes['POST /people']['body']['type']);
        self::assertNull($routes['GET /people']['body']);
    }

    public function testCollectionFiltersBecomeQueryParameters(): void
    {
        $query = self::byRoute($this->catalog())['GET /people']['query'];

        self::assertSame(['type' => 'string', 'description' => 'Name contains'], $query['name']);
        self::assertSame('array', $query['id[]']['type']);
        self::assertSame('boolean', $query['active']['type']);
    }

    public function testCustomControllersOnlyWhenAllowlisted(): void
    {
        self::assertArrayNotHasKey('GET /people/companies/my', self::byRoute($this->catalog()));

        $routes = self::byRoute($this->catalog([
            'GET /people/companies/my' => [
                'name' => 'api_my_companies',
                'description' => 'Companies the user can access.',
                'query' => ['search' => ['type' => 'string']],
            ],
        ]));

        $custom = $routes['GET /people/companies/my'];
        self::assertSame('custom', $custom['kind']);
        self::assertSame('api_my_companies', $custom['name']);
        self::assertSame('Companies the user can access.', $custom['description']);
        self::assertSame(['search' => ['type' => 'string']], $custom['query']);
        self::assertArrayNotHasKey('POST /create-account', $routes);
    }

    public function testInternalHiddenAndExcludedEndpointsAreLeftOut(): void
    {
        $routes = self::byRoute($this->catalog());

        foreach (['GET /people/hidden', 'GET /people/internal', 'GET /people/gone', 'GET /secrets', 'POST /oauth/token'] as $route) {
            self::assertArrayNotHasKey($route, $routes);
        }
    }

    public function testHealthDataIsNotOfferedToTheStoredConversations(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2) . '/config/services/services.yaml');

        self::assertStringContainsString("controleonline.mcp.api_excluded_resources: ['HealthDevice', 'HealthMetric']", $config);
    }

    public function testResourceSecurityHidesWhatTheUserCannotCall(): void
    {
        $checker = new class {
            /** @param array<string, mixed> $variables */
            public function isGranted(string $resourceClass, string $expression, array $variables = []): bool
            {
                if (str_contains($expression, 'object.')) {
                    throw new \RuntimeException('needs an object');
                }

                return !str_contains($expression, 'ROLE_SUPER');
            }
        };

        $routes = self::byRoute($this->catalog([], $checker));

        self::assertArrayNotHasKey('GET /people/admin', $routes);
        // Expressions that need the object are left to the API on the call.
        self::assertArrayHasKey('GET /people/{id}/owner', $routes);
    }

    public function testWithoutApiPlatformTheCatalogIsEmpty(): void
    {
        self::assertSame([], (new ApiPlatformMcpApiCatalog())->operations());
    }

    public function testStandaloneCustomEndpointsNeedNoApiPlatformMetadata(): void
    {
        // Plain Symfony route (Mercado Livre shipping labels): API Platform describes no such operation, and here
        // there is not even API Platform metadata — the allowlist alone must list it (api-community#549).
        $catalog = new ApiPlatformMcpApiCatalog(customTools: [
            'GET /marketplace/integrations/mercadolivre/shipments/pending' => [
                'name' => 'api_mercadolivre_shipments_pending',
                'resource' => 'MercadoLivreShipments',
                'description' => 'Pending shipments.',
                'required' => ['provider_id'],
                'query' => ['provider_id' => ['type' => 'integer', 'minimum' => 1]],
            ],
            'POST /marketplace/integrations/mercadolivre/shipments/labels' => [
                'name' => 'api_mercadolivre_shipments_labels',
                'resource' => 'MercadoLivreShipments',
                'write' => true,
                'body' => ['type' => 'object', 'required' => ['provider_id']],
            ],
            'GET /oauth/token' => ['name' => 'api_oauth_token', 'resource' => 'Token'],
            'bogus key' => ['name' => 'api_bogus'],
        ], excludedPaths: ['/oauth', '/mcp']);

        $routes = self::byRoute($catalog);

        self::assertSame([
            'GET /marketplace/integrations/mercadolivre/shipments/pending',
            'POST /marketplace/integrations/mercadolivre/shipments/labels',
        ], array_keys($routes));
        $pending = $routes['GET /marketplace/integrations/mercadolivre/shipments/pending'];
        self::assertSame('custom', $pending['kind']);
        self::assertSame('MercadoLivreShipments', $pending['resource']);
        self::assertSame(['provider_id'], $pending['required']);
        self::assertFalse($pending['write']);
        self::assertTrue($routes['POST /marketplace/integrations/mercadolivre/shipments/labels']['write']);
    }

    public function testStandaloneCustomDoesNotDuplicateAnApiPlatformOperation(): void
    {
        $routes = self::byRoute($this->catalog([
            'GET /people/companies/my' => ['name' => 'api_my_companies', 'description' => 'Mine.'],
            'GET /standalone' => ['name' => 'api_standalone', 'resource' => 'Custom'],
        ]));

        self::assertSame('api_my_companies', $routes['GET /people/companies/my']['name']);
        self::assertArrayHasKey('GET /standalone', $routes);
        self::assertSame(
            count($routes),
            count(array_unique(array_map(static fn (array $op): string => $op['method'] . ' ' . $op['path'], $routes)))
        );
    }
}
