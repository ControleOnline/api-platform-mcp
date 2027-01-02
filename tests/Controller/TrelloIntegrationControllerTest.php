<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Controller;

use ControleOnline\Controller\TrelloIntegrationController;
use ControleOnline\Entity\Config;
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
    private const BOARD = '7b1a2b3c4d5e6f7a8b9c0d1e';
    private const KEY = '0123456789abcdef0123456789abcdef0123456789abcdef';
    private const NONCE = '0123456789abcdef0123456789abcdef';

    /** @var array<string, mixed> company configs, updated by every save() */
    private array $store = [];
    protected function setUp(): void
    {
        $_ENV['TRELLO_API_KEY'] = 'appkey';
        $_ENV['TRELLO_API_SECRET'] = 'appsecret';
    }

    protected function tearDown(): void
    {
        unset($_ENV['TRELLO_API_KEY'], $_ENV['TRELLO_API_SECRET']);
    }

    /** @param array{status: int, body: mixed} $trello answer of every Trello call */
    private function controller(?People $company = null, array $trello = ['status' => 401, 'body' => ['message' => 'invalid token']]): TrelloIntegrationController
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturn($company);
        $configs = $this->createMock(ConfigService::class);
        $configs->method('getConfig')->willReturnCallback(fn ($p, string $key) => $this->store[$key] ?? null);
        $config = $this->createMock(Config::class);
        $config->method('getConfigValue')->willReturnCallback(fn () => json_encode($this->store['TRELLO'] ?? new \stdClass()));
        $config->method('setConfigValue')->willReturnCallback(function (string $v) use ($config) {
            $this->store['TRELLO'] = json_decode($v, true);

            return $config;
        });
        $configs->method('discoveryConfig')->willReturn($config);
        $client = new McpTrelloClient($configs, $em, static fn () => $trello);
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

    private function signedEvent(string $board, string $key = self::KEY): Request
    {
        $body = (string) json_encode(['model' => ['id' => $board], 'action' => ['type' => 'createCard', 'data' => [
            'board' => ['id' => $board], 'list' => ['name' => 'Ready'], 'card' => ['id' => '5f1a2b3c4d5e6f7a8b9c0d1e', 'name' => 'Phishing'],
        ]]]);
        $url = McpTrelloClient::webhookUrl(7, $key);
        $signature = base64_encode(hash_hmac('sha1', $body . $url, 'appsecret', true));

        return Request::create($url, 'POST', [], [], [], ['HTTP_X_TRELLO_WEBHOOK' => $signature], $body);
    }

    /** Trello signs with the shared app secret: a valid signature alone must not open tasks in any company. */
    public function testSignedEventForCompanyWithoutTrelloIsIgnored(): void
    {
        $response = $this->controller($this->createMock(People::class))->webhook($this->signedEvent(self::BOARD));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"action":"ignore"}', $response->getContent());
    }

    public function testSignedEventFromUnregisteredBoardOrWithoutCompanyKeyIsIgnored(): void
    {
        $this->store = ['TRELLO' => ['TOKEN' => 'companytoken', 'WEBHOOK_KEY' => self::KEY, 'BOARDS' => self::BOARD]];
        $controller = $this->controller($this->createMock(People::class));

        self::assertSame('{"action":"ignore"}', $controller->webhook($this->signedEvent('8c1a2b3c4d5e6f7a8b9c0d1e'))->getContent());
        self::assertSame('{"action":"ignore"}', $controller->webhook($this->signedEvent(self::BOARD, strrev(self::KEY)))->getContent());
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
        $request = Request::create('/integrations/trello/oauth/callback', 'POST', ['state' => '7.3.1.' . self::NONCE . '.forged', 'token' => str_repeat('a', 64)]);
        $response = $this->controller($this->createMock(People::class))->callback($request);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Não foi possível conectar o Trello', (string) $response->getContent());
        self::assertStringContainsString('Voltar ao Controle Online', (string) $response->getContent());
    }

    public function testCallbackWithTokenRefusedByTrelloShowsError(): void
    {
        $this->store = ['TRELLO' => ['STATE_NONCE' => self::NONCE]];
        $request = Request::create('/integrations/trello/oauth/callback', 'POST', ['state' => McpTrelloClient::state(7, 3, self::NONCE), 'token' => str_repeat('a', 64)]);

        self::assertSame(400, $this->controller($this->createMock(People::class))->callback($request)->getStatusCode());
    }

    public function testCallbackKeepsTokenPendingAndStateCannotBeReused(): void
    {
        $this->store = ['TRELLO' => ['TOKEN' => 'old', 'MEMBER' => 'kim', 'STATE_NONCE' => self::NONCE]];
        $controller = $this->controller($this->createMock(People::class), ['status' => 200, 'body' => ['username' => 'ana', 'fullName' => 'Ana']]);
        $post = fn () => $controller->callback(Request::create('/integrations/trello/oauth/callback', 'POST', [
            'state' => McpTrelloClient::state(7, 3, self::NONCE), 'token' => str_repeat('a', 64),
        ]));

        $first = $post();
        self::assertSame(200, $first->getStatusCode());
        self::assertStringContainsString('confirme a conexão', (string) $first->getContent());
        self::assertSame(['old', str_repeat('a', 64), '3'], [$this->store['TRELLO']['TOKEN'], $this->store['TRELLO']['PENDING_TOKEN'], $this->store['TRELLO']['PENDING_PEOPLE']]);

        self::assertSame(400, $post()->getStatusCode(), 'the same state is accepted only once');
    }

    public function testCallbackWithStateOfAnOlderLinkIsRefused(): void
    {
        $this->store = ['TRELLO' => ['STATE_NONCE' => self::NONCE]];
        $request = Request::create('/integrations/trello/oauth/callback', 'POST', ['state' => McpTrelloClient::state(7, 3, strrev(self::NONCE)), 'token' => str_repeat('a', 64)]);

        self::assertSame(400, $this->controller($this->createMock(People::class), ['status' => 200, 'body' => ['username' => 'ana']])->callback($request)->getStatusCode());
        self::assertArrayNotHasKey('PENDING_TOKEN', $this->store['TRELLO']);
    }
}
