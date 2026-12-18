<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\McpTrelloClient;
use ControleOnline\Service\McpTrelloTools;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** Trello MCP tools, OAuth state and webhook signature (api-platform-mcp#166). */
final class McpTrelloToolsTest extends TestCase
{
    private const CARD = '5f1a2b3c4d5e6f7a8b9c0d1e';
    private const LIST = '6a1a2b3c4d5e6f7a8b9c0d1e';
    private const BOARD = '7b1a2b3c4d5e6f7a8b9c0d1e';

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
    private array $calls = [];
    /** @var list<array{status: int, body: mixed}> */
    private array $responses = [];
    private ?string $saved = null;

    protected function setUp(): void
    {
        $_ENV['TRELLO_API_KEY'] = 'appkey';
        $_ENV['TRELLO_API_SECRET'] = 'appsecret';
        unset($_ENV['TRELLO_PUBLIC_URL']);
    }

    protected function tearDown(): void
    {
        unset($_ENV['TRELLO_API_KEY'], $_ENV['TRELLO_API_SECRET']);
    }

    private function client(array $configs = ['TRELLO' => ['TOKEN' => 'companytoken', 'MEMBER' => 'kim']]): McpTrelloClient
    {
        $service = $this->createMock(ConfigService::class);
        $service->method('getConfig')->willReturnCallback(static fn ($p, string $key, bool $json = false) => $configs[$key] ?? null);
        $config = $this->createMock(Config::class);
        $config->method('getConfigValue')->willReturn('{"OPEN_LIST":"Ready"}');
        $config->method('setConfigValue')->willReturnCallback(function (string $v) use ($config) {
            $this->saved = $v;

            return $config;
        });
        $service->method('discoveryConfig')->willReturn($config);

        return new McpTrelloClient($service, $this->createMock(EntityManagerInterface::class), function (string $m, string $u, array $o): array {
            $this->calls[] = [$m, $u, $o];

            return array_shift($this->responses) ?? ['status' => 200, 'body' => []];
        });
    }

    private function tools(bool $access = true, ?McpTrelloClient $client = null): McpTrelloTools
    {
        $company = $this->createMock(People::class);
        $company->method('getId')->willReturn(7);
        $user = $this->createMock(People::class);
        $user->method('getId')->willReturn(3);
        $roles = $this->createMock(PeopleRoleService::class);
        $roles->method('getCurrentPeople')->willReturn($user);
        $roles->method('canAccessCompany')->willReturn($access);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturn($company);

        return new McpTrelloTools($client ?? $this->client(), $roles, $em);
    }

    public function testReadToolsAreListedAndWritesOnlyWhenEnabled(): void
    {
        $read = array_column($this->tools()->definitions(false), 'name');
        $all = array_column($this->tools()->definitions(true), 'name');

        self::assertSame(['trello_status', 'trello_connect_url', 'trello_boards', 'trello_board', 'trello_cards', 'trello_card'], $read);
        self::assertSame([...$read, ...McpTrelloTools::WRITES], $all);
        foreach ($this->tools()->definitions(true) as $tool) {
            self::assertContains('company_id', $tool['inputSchema']['required']);
        }
    }

    public function testWriteIsRefusedWhenServerIsReadOnly(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->tools()->call('trello_comment', ['company_id' => 7, 'card_id' => self::CARD, 'text' => 'oi'], false);
    }

    public function testCompanyWithoutAccessIsRefused(): void
    {
        $this->expectExceptionMessage('not accessible');
        $this->tools(false)->call('trello_boards', ['company_id' => 7], true);
    }

    public function testCreateCardUsesCompanyTokenAndValidatesIds(): void
    {
        $this->responses[] = ['status' => 200, 'body' => ['id' => self::CARD, 'name' => 'Erro', 'idList' => self::LIST, 'shortUrl' => 'https://trello.com/c/abc']];
        $card = $this->tools()->call('trello_create_card', ['company_id' => 7, 'list_id' => self::LIST, 'name' => 'Erro', 'desc' => 'PDV parou'], true);

        self::assertSame(['id' => self::CARD, 'name' => 'Erro', 'list_id' => self::LIST, 'url' => 'https://trello.com/c/abc'], $card);
        [$method, $url, $options] = $this->calls[0];
        self::assertSame(['POST', 'https://api.trello.com/1/cards'], [$method, $url]);
        self::assertSame(['key' => 'appkey', 'token' => 'companytoken'], $options['query']);
        self::assertSame(['idList' => self::LIST, 'name' => 'Erro', 'desc' => 'PDV parou'], $options['json']);

        $this->expectException(\InvalidArgumentException::class);
        $this->tools()->call('trello_create_card', ['company_id' => 7, 'list_id' => '../members/me', 'name' => 'x'], true);
    }

    public function testMoveCardByListName(): void
    {
        $this->responses = [
            ['status' => 200, 'body' => ['id' => self::CARD, 'idBoard' => self::BOARD]],
            ['status' => 200, 'body' => [['id' => '111111111111111111111111', 'name' => 'Ready'], ['id' => self::LIST, 'name' => 'In Review']]],
            ['status' => 200, 'body' => ['id' => self::CARD, 'idList' => self::LIST]],
        ];
        $this->tools()->call('trello_move_card', ['company_id' => 7, 'card_id' => self::CARD, 'list_name' => 'in review'], true);

        self::assertSame('https://api.trello.com/1/boards/' . self::BOARD . '/lists', $this->calls[1][1]);
        self::assertSame(['PUT', 'https://api.trello.com/1/cards/' . self::CARD], [$this->calls[2][0], $this->calls[2][1]]);
        self::assertSame(self::LIST, $this->calls[2][2]['json']['idList']);
    }

    public function testCardDetailWithChecklistsAndComments(): void
    {
        $this->responses[] = ['status' => 200, 'body' => [
            'id' => self::CARD, 'name' => 'Erro', 'list' => ['name' => 'Working'],
            'labels' => [['id' => 'l', 'name' => 'bug', 'color' => 'red']],
            'checklists' => [['id' => 'c', 'name' => 'Passos', 'checkItems' => [['id' => 'i', 'name' => 'Reproduzir', 'state' => 'complete']]]],
            'actions' => [['date' => '2026-12-18', 'memberCreator' => ['fullName' => 'Kim'], 'data' => ['text' => 'Olhando']]],
        ]];
        $card = $this->tools()->call('trello_card', ['company_id' => 7, 'card_id' => self::CARD], false);

        self::assertSame('Working', $card['list']);
        self::assertSame([['id' => 'i', 'name' => 'Reproduzir', 'complete' => true]], $card['checklists'][0]['items']);
        self::assertSame('Olhando', $card['comments'][0]['text']);
        self::assertSame('commentCard', $this->calls[0][2]['query']['actions']);
    }

    public function testRegisterWebhookPointsToCompanyCallbackAndSavesIt(): void
    {
        $this->responses[] = ['status' => 200, 'body' => ['id' => 'w1', 'active' => true, 'callbackURL' => 'x']];
        $this->tools()->call('trello_register_webhook', ['company_id' => 7, 'board_id' => self::BOARD], true);

        self::assertSame('https://api.controleonline.com/integrations/trello/webhook?company=7', $this->calls[0][2]['json']['callbackURL']);
        self::assertSame(['OPEN_LIST' => 'Ready', 'BOARD' => self::BOARD, 'WEBHOOK' => 'w1'], json_decode((string) $this->saved, true));
    }

    public function testStatusNeverReturnsToken(): void
    {
        $status = $this->tools()->call('trello_status', ['company_id' => 7], false);

        self::assertTrue($status['connected']);
        self::assertSame('Ready', $status['open_list']);
        self::assertSame('Deploy', $status['reopen_list']);
        self::assertStringNotContainsString('companytoken', (string) json_encode($status));
    }

    public function testLegacyTicketTrelloCredentialsAreReused(): void
    {
        $client = $this->client(['TICKET_TRELLO' => ['API_KEY' => 'k2', 'TOKEN' => 't2', 'LIST_ID' => 'x']]);

        self::assertSame(['k2', 't2'], [$client->credentials($this->createMock(People::class))['key'], $client->credentials($this->createMock(People::class))['token']]);
        self::assertNull($this->client([])->credentials($this->createMock(People::class)));
    }

    public function testConnectUrlCarriesSignedStateThatExpires(): void
    {
        $url = $this->tools()->call('trello_connect_url', ['company_id' => 7], false)['url'];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        parse_str((string) parse_url($query['return_url'], PHP_URL_QUERY), $return);

        self::assertStringStartsWith('https://trello.com/1/authorize?', $url);
        self::assertSame(['appkey', 'read,write', 'fragment'], [$query['key'], $query['scope'], $query['callback_method']]);
        self::assertStringStartsWith('https://api.controleonline.com/integrations/trello/oauth/callback?state=', $query['return_url']);
        self::assertSame(['company' => 7, 'people' => 3], McpTrelloClient::verifyState($return['state']));
        self::assertNull(McpTrelloClient::verifyState($return['state'], time() + 3600));
        self::assertNull(McpTrelloClient::verifyState(str_replace('7.3.', '8.3.', $return['state'])));
    }

    public function testConnectValidatesTokenOnTrelloAndSavesIt(): void
    {
        $this->responses[] = ['status' => 200, 'body' => ['id' => 'm', 'username' => 'kim', 'fullName' => 'Luiz Kim']];
        $member = $this->client([])->connect($this->createMock(People::class), str_repeat('a', 64));

        self::assertSame(['member' => 'kim', 'name' => 'Luiz Kim'], $member);
        self::assertSame('https://api.trello.com/1/members/me', $this->calls[0][1]);
        self::assertSame(str_repeat('a', 64), json_decode((string) $this->saved, true)['TOKEN']);

        $this->expectException(\InvalidArgumentException::class);
        $this->client([])->connect($this->createMock(People::class), 'bad token');
    }

    public function testWebhookSignature(): void
    {
        $body = '{"action":{}}';
        $url = McpTrelloClient::webhookUrl(7);
        $signature = base64_encode(hash_hmac('sha1', $body . $url, 'appsecret', true));

        self::assertTrue(McpTrelloClient::validWebhookSignature($body, $url, $signature));
        self::assertFalse(McpTrelloClient::validWebhookSignature($body, McpTrelloClient::webhookUrl(8), $signature));
        self::assertFalse(McpTrelloClient::validWebhookSignature($body . ' ', $url, $signature));
        self::assertFalse(McpTrelloClient::validWebhookSignature($body, $url, ''));
    }
}
