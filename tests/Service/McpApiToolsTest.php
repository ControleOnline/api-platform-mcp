<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\McpApiCatalogInterface;
use ControleOnline\Service\McpApiTools;
use ControleOnline\Service\McpServerService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/** Every API endpoint as an MCP tool, plus api_list (api-community#549). */
final class McpApiToolsTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $operations = [];
    /** @var list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, mixed>|null}> */
    private array $calls = [];
    /** @var array{status: int, body: mixed} */
    private array $response = ['status' => 200, 'body' => ['ok' => true]];

    protected function setUp(): void
    {
        $this->operations = [
            self::op('People', 'GET', '/people', true, query: ['name' => ['type' => 'string'], 'id[]' => ['type' => 'array', 'items' => ['type' => 'string']]]),
            self::op('People', 'GET', '/people/{id}'),
            self::op('People', 'POST', '/people', body: ['type' => 'object']),
            self::op('People', 'PUT', '/people/{id}', body: ['type' => 'object']),
            self::op('People', 'DELETE', '/people/{id}'),
            self::op('PeopleLink', 'GET', '/people_links', true),
            self::op('People', 'GET', '/people/companies/my', true, kind: 'custom', description: 'Companies of the user.'),
        ];
    }

    /** @param string|null $oauthScopes scopes of the OAuth token of the /mcp request; null = not an OAuth caller */
    private function tools(bool $apiWriteEnabled = true, ?string $oauthScopes = null): McpApiTools
    {
        $stack = new RequestStack();
        $main = Request::create('https://api.example.com/mcp', 'POST');
        if ($oauthScopes !== null) {
            $main->attributes->set('oauth_user_id', 9);
            $main->attributes->set('oauth_scopes', $oauthScopes);
        }
        $stack->push($main);

        $catalog = new class ($this) implements McpApiCatalogInterface {
            public function __construct(private readonly McpApiToolsTest $test)
            {
            }

            public function operations(): array
            {
                return $this->test->catalogOperations();
            }
        };

        return new McpApiTools($catalog, null, function (string $method, string $path, array $query, ?array $body): array {
            $this->calls[] = [$method, $path, $query, $body];

            return $this->response;
        }, $apiWriteEnabled, $stack);
    }

    /** @return list<array<string, mixed>> */
    public function catalogOperations(): array
    {
        return $this->operations;
    }

    public function testRestOperationsBecomeToolsWithApiList(): void
    {
        $names = array_column($this->tools()->definitions(true), 'name');

        self::assertSame('api_list', $names[0]);
        foreach (['api_people_list', 'api_people_get', 'api_people_create', 'api_people_replace', 'api_people_delete',
            'api_people_link_list', 'api_people_list_people_companies_my'] as $expected) {
            self::assertContains($expected, $names);
        }
        self::assertSame(count($names), count(array_unique($names)));
        foreach ($names as $name) {
            self::assertMatchesRegularExpression('/^[a-z0-9_]{1,64}$/', $name);
        }
    }

    public function testNewEndpointAppearsWithoutChangingTheMcp(): void
    {
        $tools = $this->tools();
        self::assertNotContains('api_invoice_list', array_column($tools->definitions(false), 'name'));

        $this->operations[] = self::op('Invoice', 'GET', '/invoices', true);

        self::assertContains('api_invoice_list', array_column($tools->definitions(false), 'name'));
    }

    public function testMutationsOnlyWhenWritesAreEnabled(): void
    {
        $readOnly = array_column($this->tools()->definitions(false), 'name');

        self::assertContains('api_people_list', $readOnly);
        self::assertNotContains('api_people_create', $readOnly);
        self::assertNotContains('api_people_delete', $readOnly);

        $this->expectException(\InvalidArgumentException::class);
        $this->tools()->call('api_people_delete', ['id' => '1'], false);
    }

    public function testMutationsAreOffUnlessTheAppEnablesThem(): void
    {
        $names = array_column($this->tools(apiWriteEnabled: false)->definitions(true), 'name');

        self::assertContains('api_people_get', $names);
        self::assertNotContains('api_people_create', $names);
        self::assertNotContains('api_people_replace', $names);
        self::assertNotContains('api_people_delete', $names);

        $this->expectException(\InvalidArgumentException::class);
        $this->tools(apiWriteEnabled: false)->call('api_people_delete', ['id' => '1'], true);
    }

    public function testOAuthReadScopeOnlyReachesReads(): void
    {
        foreach (['mcp:read', '', 'mcp:read mcp:writer'] as $scopes) {
            $tools = $this->tools(oauthScopes: $scopes);
            $names = array_column($tools->definitions(true), 'name');
            self::assertContains('api_people_list', $names);
            self::assertContains('api_people_get', $names);
            foreach (['api_people_create', 'api_people_replace', 'api_people_delete'] as $mutation) {
                self::assertNotContains($mutation, $names, "scope '{$scopes}' must not see {$mutation}");
            }
            try {
                $tools->call('api_people_delete', ['id' => '1'], true);
                self::fail("scope '{$scopes}' ran a mutation");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('Unknown tool', $e->getMessage());
            }
        }
        self::assertSame([], $this->calls);

        $names = array_column($this->tools(oauthScopes: 'mcp:read mcp:write')->definitions(true), 'name');
        self::assertContains('api_people_delete', $names);
    }

    public function testToolsCarryReadOnlyAnnotations(): void
    {
        $annotations = array_column($this->tools()->definitions(true), 'annotations', 'name');

        self::assertSame(['readOnlyHint' => true, 'destructiveHint' => false], $annotations['api_list']);
        self::assertTrue($annotations['api_people_get']['readOnlyHint']);
        self::assertFalse($annotations['api_people_create']['readOnlyHint']);
        self::assertFalse($annotations['api_people_create']['destructiveHint']);
        self::assertFalse($annotations['api_people_delete']['readOnlyHint']);
        self::assertTrue($annotations['api_people_delete']['destructiveHint']);
    }

    public function testInputSchemaHasPathParamsFiltersPaginationAndBody(): void
    {
        $tools = array_column($this->tools()->definitions(true), 'inputSchema', 'name');

        self::assertSame(['id'], $tools['api_people_get']['required']);
        self::assertArrayHasKey('name', $tools['api_people_list']['properties']);
        self::assertArrayHasKey('page', $tools['api_people_list']['properties']);
        self::assertArrayHasKey('itemsPerPage', $tools['api_people_list']['properties']);
        self::assertSame(['body'], $tools['api_people_create']['required']);
        self::assertSame(['id', 'body'], $tools['api_people_replace']['required']);
        self::assertFalse($tools['api_people_get']['additionalProperties']);
    }

    public function testCallRunsTheEndpointWithPathQueryAndBody(): void
    {
        $tools = $this->tools();

        self::assertSame(['status' => 200, 'data' => ['ok' => true]], $tools->call('api_people_get', ['id' => 7], false));
        $tools->call('api_people_list', ['name' => 'Ana', 'page' => 2, 'id[]' => ['1', '2']], false);
        $tools->call('api_people_replace', ['id' => 'a/b', 'body' => ['name' => 'Bia']], true);

        self::assertSame([
            ['GET', '/people/7', [], null],
            ['GET', '/people', ['name' => 'Ana', 'page' => 2, 'id' => ['1', '2']], null],
            ['PUT', '/people/a%2Fb', [], ['name' => 'Bia']],
        ], $this->calls);
    }

    public function testArgumentsAreValidatedBeforeTheApiIsCalled(): void
    {
        $tools = $this->tools();
        $cases = [
            ['api_people_get', [], 'Argument id is required.'],
            ['api_people_get', ['id' => '1', 'foo' => 'x'], 'Unknown argument foo.'],
            ['api_people_list', ['page' => 'two'], 'Argument page must be of type integer.'],
            ['api_people_list', ['page' => 0], 'Argument page must be at least 1.'],
            ['api_people_create', [], 'Argument body is required.'],
            ['api_people_create', ['body' => ['a', 'b']], 'Argument body must be of type object.'],
            ['api_people_get', ['id' => '..'], 'Argument id is not a valid identifier.'],
        ];
        foreach ($cases as [$name, $arguments, $message]) {
            try {
                $tools->call($name, $arguments, true);
                self::fail("{$name} accepted invalid arguments");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        self::assertSame([], $this->calls);
    }

    public function testApiErrorsComeBackWithTheirStatus(): void
    {
        $this->response = ['status' => 422, 'body' => ['violations' => [['propertyPath' => 'name', 'message' => 'This value should not be blank.']]]];

        try {
            $this->tools()->call('api_people_create', ['body' => ['name' => '']], true);
            self::fail('API error not reported');
        } catch (\InvalidArgumentException $e) {
            $error = json_decode($e->getMessage(), true);
            self::assertSame(422, $error['status']);
            self::assertSame('name', $error['error']['violations'][0]['propertyPath']);
        }
    }

    public function testApiListGroupsEndpointsByResource(): void
    {
        $list = $this->tools()->call('api_list', [], false);

        self::assertSame(['People', 'PeopleLink'], array_column($list['resources'], 'resource'));
        self::assertSame(4, $list['total']); // reads only: list, get, custom, people_links
        $people = $list['resources'][0]['operations'];
        self::assertContains('api_people_get', array_column($people, 'tool'));
        self::assertContains('custom', array_column($people, 'kind'));

        $custom = $this->tools()->call('api_list', ['resource' => 'people', 'kind' => 'custom'], true);
        self::assertSame(1, $custom['total']);
        self::assertSame('/people/companies/my', $custom['resources'][0]['operations'][0]['path']);

        $this->expectException(\InvalidArgumentException::class);
        $this->tools()->call('api_list', ['kind' => 'other'], false);
    }

    public function testConfiguredNameAndCollisionsKeepNamesUnique(): void
    {
        $this->operations = [
            self::op('People', 'GET', '/people', true),
            self::op('People', 'GET', '/people/{id}/emails', true),
            self::op('People', 'GET', '/my/companies', true, kind: 'custom', name: 'api_my_companies'),
            self::op(str_repeat('VeryLongResource', 6), 'GET', '/long', true),
        ];

        $names = array_column($this->tools()->definitions(false), 'name');

        self::assertContains('api_people_list', $names);
        self::assertContains('api_people_list_people_emails', $names);
        self::assertContains('api_my_companies', $names);
        self::assertSame(count($names), count(array_unique($names)));
        foreach ($names as $name) {
            self::assertLessThanOrEqual(64, strlen($name));
        }
    }

    public function testAllowlistedCustomWriteNeedsMcpWriteButNotTheGlobalSwitch(): void
    {
        // Shipping labels: one reviewed custom mutation, api_write_enabled stays off, REST mutations stay hidden.
        $this->operations[] = self::op('MercadoLivreShipments', 'GET',
            '/marketplace/integrations/mercadolivre/shipments/pending', kind: 'custom',
            name: 'api_mercadolivre_shipments_pending',
            query: ['provider_id' => ['type' => 'integer', 'minimum' => 1]], required: ['provider_id']);
        $this->operations[] = self::op('MercadoLivreShipments', 'POST',
            '/marketplace/integrations/mercadolivre/shipments/labels', kind: 'custom',
            name: 'api_mercadolivre_shipments_labels', write: true,
            body: ['type' => 'object', 'additionalProperties' => false, 'required' => ['provider_id'], 'properties' => [
                'provider_id' => ['type' => 'integer', 'minimum' => 1],
                'order_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]],
                'only_unprinted' => ['type' => 'boolean'],
                'format' => ['type' => 'string', 'enum' => ['pdf', 'zpl2']],
            ]]);

        $read = array_column($this->tools(apiWriteEnabled: false, oauthScopes: 'mcp:read')->definitions(true), 'name');
        self::assertContains('api_mercadolivre_shipments_pending', $read);
        self::assertNotContains('api_mercadolivre_shipments_labels', $read);
        self::assertNotContains('api_people_create', $read);

        $write = $this->tools(apiWriteEnabled: false, oauthScopes: 'mcp:read mcp:write');
        $names = array_column($write->definitions(true), 'name');
        self::assertContains('api_mercadolivre_shipments_labels', $names);
        self::assertNotContains('api_people_create', $names);
        self::assertNotContains('api_people_delete', $names);

        $schemas = array_column($write->definitions(true), 'inputSchema', 'name');
        self::assertSame(['provider_id'], $schemas['api_mercadolivre_shipments_pending']['required']);
        self::assertSame(['body'], $schemas['api_mercadolivre_shipments_labels']['required']);

        $result = $write->call('api_mercadolivre_shipments_pending', ['provider_id' => 1], true);
        self::assertSame(200, $result['status']);
        $write->call('api_mercadolivre_shipments_labels',
            ['body' => ['provider_id' => 1, 'only_unprinted' => true, 'format' => 'pdf']], true);
        self::assertSame(
            ['POST', '/marketplace/integrations/mercadolivre/shipments/labels', [],
                ['provider_id' => 1, 'only_unprinted' => true, 'format' => 'pdf']],
            $this->calls[1]
        );

        foreach ([
            ['api_mercadolivre_shipments_pending', []],
            ['api_mercadolivre_shipments_labels', ['body' => []]],
            ['api_mercadolivre_shipments_labels', ['body' => ['provider_id' => 1, 'format' => 'png']]],
            ['api_mercadolivre_shipments_labels', ['body' => ['provider_id' => 1, 'order_ids' => ['x']]]],
            ['api_mercadolivre_shipments_labels', ['body' => ['provider_id' => 1, 'surprise' => true]]],
        ] as [$tool, $arguments]) {
            try {
                $write->call($tool, $arguments, true);
                self::fail("{$tool} accepted invalid arguments");
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertCount(2, $this->calls);
    }

    public function testServedByTheMcpServer(): void
    {
        $server = new McpServerService(false, toolProviders: [$this->tools()]);

        $names = array_column($server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'], 'name');
        self::assertContains('api_list', $names);
        self::assertContains('api_people_create', $names);

        $this->response = ['status' => 403, 'body' => ['detail' => 'Access Denied.']];
        $denied = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => 'api_people_get', 'arguments' => ['id' => '1']]]);
        self::assertTrue($denied['result']['isError']);
        self::assertStringContainsString('Access Denied.', $denied['result']['content'][0]['text']);
    }

    /**
     * @param array<string, array<string, mixed>> $query
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    /**
     * @param list<string> $required
     */
    private static function op(string $resource, string $method, string $path, bool $collection = false, string $kind = 'rest',
        string $description = '', array $query = [], ?array $body = null, ?string $name = null,
        array $required = [], bool $write = false): array
    {
        $operation = compact('resource', 'method', 'path', 'collection', 'kind', 'description', 'query', 'body', 'required', 'write');
        if ($name !== null) {
            $operation['name'] = $name;
        }

        return $operation;
    }
}
