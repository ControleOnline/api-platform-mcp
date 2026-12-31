<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Gateway;

use ControleOnline\Gateway\AccessToken;
use ControleOnline\Gateway\ApiClient;
use ControleOnline\Gateway\ApiTool;
use ControleOnline\Gateway\CatalogReader;
use ControleOnline\Gateway\GatewayController;
use ControleOnline\Gateway\McpProtocol;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

final class GatewayControllerTest extends TestCase
{
    private const RESOURCE = 'https://mcp.example.test';
    private const READ = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"api","arguments":{"action":"read","operation":"GET /orders"}}}';

    private array $apiRequests = [];

    #[DataProvider('unusableTokens')]
    public function testTokenNotMeantForThisServiceNeverReachesTheApi(?string $authorization): void
    {
        $response = $this->send(self::READ, $authorization, []);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('resource_metadata="https://mcp.example.test/.well-known/oauth-protected-resource"', (string) $response->headers->get('WWW-Authenticate'));
        self::assertSame([], $this->apiRequests);
    }

    public static function unusableTokens(): iterable
    {
        yield 'none' => [null];
        yield 'other audience' => [self::token(['aud' => 'https://api.example.test/mcp/x'])];
        yield 'expired' => [self::token(['exp' => 1])];
        yield 'not a JWT' => ['Bearer abc'];
        yield 'basic' => ['Basic YTpi'];
    }

    public function testTokenRefusedByTheApiIsA401EvenOnInitialize(): void
    {
        $response = $this->send('{"jsonrpc":"2.0","id":1,"method":"initialize"}', self::token(), [new MockResponse('{}', ['http_code' => 401])]);

        self::assertSame(401, $response->getStatusCode());
    }

    public function testTokenRevokedDuringTheSessionIsA401(): void
    {
        self::assertSame(401, $this->send(self::READ, self::token(), [self::catalog(), new MockResponse('{}', ['http_code' => 401]), new MockResponse('{}', ['http_code' => 401])])->getStatusCode());
    }

    public function testDisconnectedIntegrationIsNotASignInProblem(): void
    {
        $response = $this->send(self::READ, self::token(), [self::catalog(), new MockResponse('{"error":"not_connected"}', ['http_code' => 401]), self::catalog()]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('not_connected', (string) $response->getContent());
    }

    public function testApiOutageIsNotASignInProblem(): void
    {
        self::assertSame(502, $this->send(self::READ, self::token(), [new MockResponse('oops', ['http_code' => 500])])->getStatusCode());
    }

    public function testForwardsOnlyTokenAndLanguage(): void
    {
        $token = self::token();
        $response = $this->send(self::READ, $token, [self::catalog(), new MockResponse('[]')], ['HTTP_APP_DOMAIN' => 'other.example', 'HTTP_API_TOKEN' => 'x', 'HTTP_COOKIE' => 'a=b', 'HTTP_ACCEPT_LANGUAGE' => 'pt-BR']);

        self::assertSame(200, $response->getStatusCode());
        [$url, $headers] = $this->apiRequests[1];
        self::assertSame('https://api.example.test/orders?itemsPerPage=20', $url);
        self::assertContains('Authorization: ' . $token, $headers);
        self::assertContains('Accept-Language: pt-BR', $headers);
        self::assertStringNotContainsStringIgnoringCase('app-domain', implode("\n", $headers));
        self::assertStringNotContainsStringIgnoringCase('api-token', implode("\n", $headers));
        self::assertStringNotContainsStringIgnoringCase('cookie', implode("\n", $headers));
    }

    public function testNotificationsHaveNoAnswer(): void
    {
        $response = $this->send('{"jsonrpc":"2.0","method":"notifications/initialized"}', self::token(), [self::catalog()]);

        self::assertSame([202, ''], [$response->getStatusCode(), $response->getContent()]);
    }

    private function send(string $body, ?string $authorization, array $answers, array $server = []): Response
    {
        $request = Request::create('/', 'POST', server: $server + array_filter(['HTTP_AUTHORIZATION' => $authorization]), content: $body);
        $stack = new RequestStack();
        $stack->push($request);
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            $this->apiRequests[] = [$url, $options['headers']];

            return array_shift($answers) ?? throw new \LogicException('Unexpected API call ' . $url);
        });
        $api = new ApiClient($http, $stack, 'https://api.example.test/');
        $catalog = new CatalogReader($api, new ArrayAdapter(), $stack);

        return (new GatewayController(
            new McpProtocol(new ApiTool($catalog, $api->request(...))),
            $catalog,
            new AccessToken(self::RESOURCE),
            self::RESOURCE,
            'https://api.example.test'
        ))->mcp($request);
    }

    private static function catalog(): MockResponse
    {
        return new MockResponse((string) json_encode(['areas' => [], 'operations' => [[
            'area' => 'orders', 'resource' => 'Order', 'keywords' => '', 'method' => 'GET', 'path' => '/orders',
            'collection' => true, 'kind' => 'rest', 'description' => '', 'query' => [], 'body' => null,
        ]]]));
    }

    private static function token(array $claims = []): string
    {
        $claims += ['aud' => self::RESOURCE, 'exp' => time() + 600, 'scope' => 'mcp:read'];

        return 'Bearer h.' . rtrim(strtr(base64_encode((string) json_encode($claims)), '+/', '-_'), '=') . '.s';
    }
}
