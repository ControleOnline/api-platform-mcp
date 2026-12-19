<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\McpApiRequestDispatcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** API endpoints of the MCP tools run through the API kernel as the caller (api-community#549). */
final class McpApiRequestDispatcherTest extends TestCase
{
    /** @var list<array{0: Request, 1: int, 2: bool}> */
    private array $handled = [];

    private function dispatcher(Response $response): McpApiRequestDispatcher
    {
        $main = Request::create('https://api.example.com/mcp/shop.example.com', 'POST', [], [], [], [], '{"jsonrpc":"2.0"}');
        $main->headers->set('Authorization', 'Bearer user-token');
        $main->headers->set('API-TOKEN', 'secret');
        $main->headers->set('Accept-Language', 'pt-BR');
        $main->cookies->set('PHPSESSID', 'session');
        $main->headers->set('app-domain', 'shop.example.com');
        $main->headers->set('Content-Type', 'application/json-rpc');
        $main->attributes->set('app-domain', 'shop.example.com');
        $stack = new RequestStack();
        $stack->push($main);

        $kernel = new class ($this, $response) implements HttpKernelInterface {
            public function __construct(private readonly McpApiRequestDispatcherTest $test, private readonly Response $response)
            {
            }

            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                $this->test->record($request, $type, $catch);

                return $this->response;
            }
        };

        return new McpApiRequestDispatcher($kernel, $stack);
    }

    public function record(Request $request, int $type, bool $catch): void
    {
        $this->handled[] = [$request, $type, $catch];
    }

    public function testSubRequestCarriesTenantButNotCredentials(): void
    {
        $result = $this->dispatcher(new Response('{"id":5,"name":"Ana"}', 201))
            ->dispatch('POST', '/people', ['x' => '1', 'id' => ['2', '3']], ['name' => 'Ana']);

        self::assertSame(['status' => 201, 'body' => ['id' => 5, 'name' => 'Ana']], $result);
        [$request, $type, $catch] = $this->handled[0];
        self::assertSame(HttpKernelInterface::SUB_REQUEST, $type);
        self::assertTrue($catch, 'the API must turn exceptions into its own error responses');
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/people', $request->getPathInfo());
        self::assertSame('1', $request->query->get('x'));
        self::assertSame(['2', '3'], $request->query->all('id'));
        self::assertSame([], $request->request->all());
        self::assertSame('api.example.com', $request->getHost());
        // Credentials are not copied: the sub-request runs with the token already authenticated on /mcp.
        self::assertFalse($request->headers->has('Authorization'));
        self::assertFalse($request->headers->has('API-TOKEN'));
        self::assertSame([], $request->cookies->all());
        self::assertSame('pt-BR', $request->headers->get('Accept-Language'));
        self::assertSame('shop.example.com', $request->headers->get('app-domain'));
        self::assertSame('shop.example.com', $request->attributes->get('app-domain'));
        self::assertSame('application/json', $request->headers->get('Content-Type'));
        self::assertSame('{"name":"Ana"}', $request->getContent());
    }

    public function testPatchUsesMergePatchAndReadsHaveNoBody(): void
    {
        $dispatcher = $this->dispatcher(new Response('', 204));

        self::assertSame(['status' => 204, 'body' => null], $dispatcher->dispatch('PATCH', '/people/1', [], ['name' => 'B']));
        self::assertSame('application/merge-patch+json', $this->handled[0][0]->headers->get('Content-Type'));

        $dispatcher->dispatch('GET', '/people/1');
        self::assertSame('', $this->handled[1][0]->getContent());
        self::assertFalse($this->handled[1][0]->headers->has('Content-Type'));
    }

    public function testApiErrorsAreReturnedAsTheApiSentThem(): void
    {
        $result = $this->dispatcher(new Response('{"title":"An error occurred","detail":"Access Denied."}', 403))
            ->dispatch('GET', '/people/1');

        self::assertSame(403, $result['status']);
        self::assertSame('Access Denied.', $result['body']['detail']);

        self::assertSame(['status' => 500, 'body' => 'plain failure'], $this->dispatcher(new Response('plain failure', 500))->dispatch('GET', '/x'));
    }
}
