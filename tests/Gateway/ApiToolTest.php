<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Gateway;

use ControleOnline\Gateway\ApiClient;
use ControleOnline\Gateway\ApiTool;
use ControleOnline\Gateway\CatalogReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ApiToolTest extends TestCase
{
    /** @var list<array{string, string, array<string, mixed>, array<string, mixed>|null}> */
    private array $calls = [];
    private int $catalogReads = 0;
    private array $answer = ['status' => 200, 'body' => ['ok' => true]];

    public function testOneToolWithExplicitReadAndWrite(): void
    {
        $tools = $this->tool()->definitions(true);

        self::assertSame(['api'], array_column($tools, 'name'));
        self::assertSame(['search', 'describe', 'read', 'write'], $tools[0]['inputSchema']['properties']['action']['enum']);
        self::assertFalse($tools[0]['annotations']['readOnlyHint']);
    }

    public function testReadOnlyConnectionHasNoWriteAction(): void
    {
        $tools = $this->tool()->definitions(false);

        self::assertSame(['search', 'describe', 'read'], $tools[0]['inputSchema']['properties']['action']['enum']);
        self::assertTrue($tools[0]['annotations']['readOnlyHint']);
    }

    public function testSplitVariantMovesWritesToASecondTool(): void
    {
        $tools = $this->tool(true)->definitions(true);

        self::assertSame(['api', 'api_write'], array_column($tools, 'name'));
        self::assertSame([true, false], array_map(static fn (array $tool): bool => $tool['annotations']['readOnlyHint'], $tools));
        self::assertCount(1, $this->tool(true)->definitions(false));

        $this->tool(true)->call('api_write', ['operation' => 'POST /shop/stock', 'body' => ['stock' => 1]], true);
        self::assertSame([['POST', '/shop/stock', [], ['stock' => 1]]], $this->calls);
    }

    public function testSearchWithoutQueryListsAreas(): void
    {
        self::assertSame(
            ['areas' => [['area' => 'orders', 'about' => 'Pedidos', 'operations' => 2], ['area' => 'shop', 'about' => 'shop', 'operations' => 2]]],
            $this->tool()->call('api', ['action' => 'search'], false)
        );
    }

    #[DataProvider('searches')]
    public function testSearchUnderstandsEverydayWords(string $query, string $first): void
    {
        $found = $this->tool()->call('api', ['action' => 'search', 'query' => $query], false);

        self::assertSame($first, $found['operations'][0]['operation']);
    }

    public static function searches(): iterable
    {
        yield 'Portuguese plural' => ['pedidos', 'GET /orders'];
        yield 'English' => ['orders', 'GET /orders'];
        yield 'accents and case' => ['SITUAÇÃO do pedido', 'GET /orders'];
        yield 'two words' => ['atualizar estoque', 'POST /shop/stock'];
    }

    public function testSearchIsPagedAndShort(): void
    {
        $operations = [];
        for ($i = 0; $i < 30; ++$i) {
            $operations[] = ['path' => "/orders/x{$i}"] + self::operations()[0];
        }
        $page = $this->tool(operations: $operations)->call('api', ['action' => 'search', 'query' => 'pedido', 'page' => 2], false);

        self::assertSame([30, 2, 12, 3], [$page['total'], $page['page'], count($page['operations']), $page['next_page']]);
    }

    public function testDescribeGivesParametersAndExample(): void
    {
        $view = $this->tool()->call('api', ['action' => 'describe', 'operation' => 'POST /shop/stock'], false);

        self::assertSame('write', $view['access']);
        self::assertSame(['operation' => 'POST /shop/stock', 'body' => ['stock' => 1]], $view['example']);
    }

    public function testReadSendsPathQueryAndAShortPage(): void
    {
        $this->tool()->call('api', ['action' => 'read', 'operation' => 'GET /orders', 'params' => ['status' => 3, 'id' => [1, 2]]], false);
        $this->tool()->call('api', ['action' => 'read', 'operation' => 'GET /orders/{id}', 'params' => ['id' => 'a/b']], false);

        self::assertSame([
            ['GET', '/orders', ['status' => 3, 'id' => [1, 2], 'itemsPerPage' => 20], null],
            ['GET', '/orders/a%2Fb', [], null],
        ], $this->calls);
    }

    #[DataProvider('refusals')]
    public function testRefusesBeforeCallingTheApi(string $message, array $arguments, bool $mayWrite = true, bool $split = false): void
    {
        try {
            $this->tool($split)->call('api', $arguments, $mayWrite);
            self::fail('Expected a refusal.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
        }
        self::assertSame([], $this->calls);
    }

    public static function refusals(): iterable
    {
        yield 'write as read' => ['it needs action=write', ['action' => 'read', 'operation' => 'POST /shop/stock']];
        yield 'write served by GET as read' => ['it needs action=write', ['action' => 'read', 'operation' => 'GET /shop/sync']];
        yield 'read as write' => ['use action=read', ['action' => 'write', 'operation' => 'GET /orders']];
        yield 'write without scope' => ['mcp:write', ['action' => 'write', 'operation' => 'POST /shop/stock'], false];
        yield 'write in the read tool' => ['api_write', ['action' => 'write', 'operation' => 'POST /shop/stock'], true, true];
        yield 'unknown operation' => ['Similar: GET /orders', ['action' => 'read', 'operation' => 'GET /order']];
        yield 'unknown parameter' => ['Accepted: id', ['action' => 'read', 'operation' => 'GET /orders/{id}', 'params' => ['id' => 1, 'x' => 1]]];
        yield 'missing parameter' => ['Missing in params: id', ['action' => 'read', 'operation' => 'GET /orders/{id}']];
        yield 'path traversal' => ['not a valid identifier', ['action' => 'read', 'operation' => 'GET /orders/{id}', 'params' => ['id' => '..']]];
        yield 'no action' => ['action must be', []];
    }

    public function testApiErrorsComeBackClearAndWithoutTraces(): void
    {
        $this->answer = ['status' => 422, 'body' => ['detail' => 'stock: invalid', 'trace' => ['secret/path.php']]];
        try {
            $this->tool()->call('api', ['action' => 'write', 'operation' => 'POST /shop/stock'], true);
            self::fail('Expected the API error.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                ['status' => 422, 'api_error' => ['detail' => 'stock: invalid'], 'hint' => 'Check params and body with action=describe.'],
                json_decode($exception->getMessage(), true)
            );
        }
    }

    public function testCatalogIsCachedPerToken(): void
    {
        $cache = new ArrayAdapter();
        foreach (['a', 'a', 'b'] as $token) {
            $this->tool(cache: $cache, token: $token)->call('api', ['action' => 'search'], false);
        }

        self::assertSame(2, $this->catalogReads);
    }

    private function tool(bool $split = false, ?array $operations = null, ?ArrayAdapter $cache = null, string $token = 'a'): ApiTool
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]));
        $http = new MockHttpClient(function () use ($operations): JsonMockResponse {
            ++$this->catalogReads;

            return new JsonMockResponse(['areas' => ['orders' => 'Pedidos'], 'operations' => $operations ?? self::operations()]);
        });

        return new ApiTool(
            new CatalogReader(new ApiClient($http, $stack, 'https://api.test'), $cache ?? new ArrayAdapter(), $stack),
            function (string $method, string $path, array $query, ?array $body): array {
                $this->calls[] = [$method, $path, $query, $body];

                return $this->answer;
            },
            $split
        );
    }

    /** @return list<array<string, mixed>> */
    private static function operations(): array
    {
        $order = ['area' => 'orders', 'resource' => 'Order', 'keywords' => 'pedido venda', 'method' => 'GET', 'kind' => 'rest', 'description' => '', 'query' => [], 'body' => null];
        $shop = ['area' => 'shop', 'resource' => 'Shop', 'keywords' => 'estoque', 'kind' => 'custom', 'collection' => false, 'query' => [], 'body' => null, 'write' => true];

        return [
            ['path' => '/orders', 'collection' => true, 'query' => ['status' => ['type' => 'integer'], 'id[]' => ['type' => 'array']]] + $order,
            ['path' => '/orders/{id}', 'collection' => false] + $order,
            ['method' => 'POST', 'path' => '/shop/stock', 'description' => 'Atualiza o saldo.', 'body' => [
                'type' => 'object', 'properties' => ['stock' => ['type' => 'integer', 'minimum' => 0]], 'required' => ['stock'],
            ]] + $shop,
            ['method' => 'GET', 'path' => '/shop/sync', 'description' => 'Envia tudo.'] + $shop,
        ];
    }
}
