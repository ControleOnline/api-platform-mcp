<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Controller;

use ControleOnline\Controller\TrelloIntegrationController;
use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\McpTrelloClient;
use ControleOnline\Service\McpTrelloWebhook;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Public Trello routes: OAuth callback and webhook (api-platform-mcp#166). */
final class TrelloIntegrationControllerTest extends TestCase
{
    protected function setUp(): void
    {
        $_ENV['TRELLO_API_KEY'] = 'appkey';
        $_ENV['TRELLO_API_SECRET'] = 'appsecret';
    }

    protected function tearDown(): void
    {
        unset($_ENV['TRELLO_API_KEY'], $_ENV['TRELLO_API_SECRET']);
    }

    private function controller(?People $company = null): TrelloIntegrationController
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturn($company);
        $client = new McpTrelloClient($this->createMock(ConfigService::class), $em, static fn () => ['status' => 401, 'body' => ['message' => 'invalid token']]);
        $webhook = new McpTrelloWebhook($em, $this->createMock(StatusService::class), $client);

        return new TrelloIntegrationController($client, $webhook, $em);
    }

    public function testRoutesArePublishedOnTheIssuePaths(): void
    {
        $prefix = (new \ReflectionClass(TrelloIntegrationController::class))->getAttributes(Route::class)[0]->getArguments()[0];
        $callback = (new \ReflectionMethod(TrelloIntegrationController::class, 'callback'))->getAttributes(Route::class)[0]->getArguments();
        $webhook = (new \ReflectionMethod(TrelloIntegrationController::class, 'webhook'))->getAttributes(Route::class)[0]->getArguments();

        self::assertSame('/integrations/trello' . '/oauth/callback', $prefix . $callback[0]);
        self::assertSame(McpTrelloClient::CALLBACK_PATH, $prefix . $callback[0]);
        self::assertSame(McpTrelloClient::WEBHOOK_PATH, $prefix . $webhook[0]);
        self::assertContains('HEAD', $webhook['methods']);
    }

    public function testWebhookAnswersTrelloVerificationHead(): void
    {
        self::assertSame(200, $this->controller()->webhook(Request::create('/integrations/trello/webhook', 'HEAD'))->getStatusCode());
    }

    public function testWebhookWithoutValidSignatureIsRejected(): void
    {
        $request = Request::create('/integrations/trello/webhook?company=7', 'POST', [], [], [], ['HTTP_X_TRELLO_WEBHOOK' => 'forged'], '{}');

        self::assertSame(401, $this->controller()->webhook($request)->getStatusCode());
    }

    public function testSignedEventWithoutCardIsAcceptedAndIgnored(): void
    {
        $body = '{"action":{"type":"updateBoard","data":{}}}';
        $signature = base64_encode(hash_hmac('sha1', $body . McpTrelloClient::webhookUrl(7), 'appsecret', true));
        $company = $this->createMock(People::class);
        $request = Request::create('/integrations/trello/webhook?company=7', 'POST', [], [], [], ['HTTP_X_TRELLO_WEBHOOK' => $signature], $body);
        $response = $this->controller($company)->webhook($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"action":"ignore"}', $response->getContent());
    }

    public function testCallbackGetRelaysFragmentTokenWithoutRawJson(): void
    {
        $response = $this->controller()->callback(Request::create('/integrations/trello/oauth/callback?state=x', 'GET'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('text/html', (string) $response->headers->get('Content-Type'));
        self::assertStringContainsString('location.hash', (string) $response->getContent());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testCallbackWithInvalidStateShowsPortugueseError(): void
    {
        $request = Request::create('/integrations/trello/oauth/callback', 'POST', ['state' => '7.3.1.forged', 'token' => str_repeat('a', 64)]);
        $response = $this->controller($this->createMock(People::class))->callback($request);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Não foi possível conectar o Trello', (string) $response->getContent());
        self::assertStringContainsString('Voltar ao Controle Online', (string) $response->getContent());
    }

    public function testCallbackWithTokenRefusedByTrelloShowsError(): void
    {
        $request = Request::create('/integrations/trello/oauth/callback', 'POST', ['state' => McpTrelloClient::state(7, 3), 'token' => str_repeat('a', 64)]);

        self::assertSame(400, $this->controller($this->createMock(People::class))->callback($request)->getStatusCode());
    }
}
