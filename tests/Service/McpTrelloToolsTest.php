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
    /** @var array<string, mixed> configs of the company, updated by every save() */
    private array $store = [];
    private const KEY = '0123456789abcdef0123456789abcdef0123456789abcdef';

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
        $this->store = $configs;
        $service = $this->createMock(ConfigService::class);
        $service->method('getConfig')->willReturnCallback(fn ($p, string $key, bool $json = false) => $this->store[$key] ?? null);
        $config = $this->createMock(Config::class);
        $config->method('getConfigValue')->willReturnCallback(fn () => json_encode($this->store['TRELLO'] ?? new \stdClass()));
        $config->method('setConfigValue')->willReturnCallback(function (string $v) use ($config) {
            $this->saved = $v;
            $this->store['TRELLO'] = json_decode($v, true);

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

        self::assertSame(['trello_status', 'trello_connect_url', 'trello_confirm_connection', 'trello_boards', 'trello_board', 'trello_cards', 'trello_card'], $read);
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

    public function testRegisterWebhookUsesSecretCompanyKeyAndSavesTheBoard(): void
    {
        $client = $this->client();
        $this->responses[] = ['status' => 200, 'body' => ['id' => 'w1', 'active' => true, 'callbackURL' => 'x']];
        $result = $this->tools(true, $client)->call('trello_register_webhook', ['company_id' => 7, 'board_id' => self::BOARD], true);

        $key = $this->store['TRELLO']['WEBHOOK_KEY'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $key);
        self::assertSame('https://api.controleonline.com/integrations/trello/webhook?company=7&key=' . $key, $this->calls[0][2]['json']['callbackURL']);
        self::assertSame([self::BOARD, self::BOARD, 'w1'], [$this->store['TRELLO']['BOARD'], $this->store['TRELLO']['BOARDS'], $this->store['TRELLO']['WEBHOOK']]);
        self::assertStringNotContainsString($key, (string) json_encode($result));

        // A second board is added to the list and the company key is reused.
        $this->tools(true, $client)->call('trello_register_webhook', ['company_id' => 7, 'board_id' => self::LIST], true);
        self::assertSame($key, $this->store['TRELLO']['WEBHOOK_KEY']);
        self::assertSame(self::BOARD . ',' . self::LIST, $this->store['TRELLO']['BOARDS']);
    }

    public function testStatusNeverReturnsTokensOrWebhookKey(): void
    {
        $client = $this->client(['TRELLO' => ['TOKEN' => 'companytoken', 'MEMBER' => 'kim', 'WEBHOOK_KEY' => self::KEY, 'BOARDS' => self::BOARD,
            'PENDING_TOKEN' => 'pendingtoken', 'PENDING_MEMBER' => 'ana', 'PENDING_PEOPLE' => '3', 'PENDING_AT' => (string) time()]]);
        $status = $this->tools(true, $client)->call('trello_status', ['company_id' => 7], false);

        self::assertTrue($status['connected']);
        self::assertSame(['kim', 'ana', true], [$status['member'], $status['pending_member'], $status['pending_started_by_you']]);
        self::assertSame('Ready', $status['open_list']);
        self::assertSame('Deploy', $status['reopen_list']);
        self::assertSame([self::BOARD], $status['webhook_boards']);
        foreach (['companytoken', 'pendingtoken', self::KEY] as $secret) {
            self::assertStringNotContainsString($secret, (string) json_encode($status));
        }
    }

    public function testLegacyTicketTrelloCredentialsAreReused(): void
    {
        $client = $this->client(['TICKET_TRELLO' => ['API_KEY' => 'k2', 'TOKEN' => 't2', 'LIST_ID' => 'x']]);

        self::assertSame(['k2', 't2'], [$client->credentials($this->createMock(People::class))['key'], $client->credentials($this->createMock(People::class))['token']]);
        self::assertNull($this->client([])->credentials($this->createMock(People::class)));
    }

    public function testConnectUrlCarriesSignedSingleUseStateThatExpires(): void
    {
        $client = $this->client();
        $url = $this->tools(true, $client)->call('trello_connect_url', ['company_id' => 7], false)['url'];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        parse_str((string) parse_url($query['return_url'], PHP_URL_QUERY), $return);

        self::assertStringStartsWith('https://trello.com/1/authorize?', $url);
        self::assertSame(['appkey', 'read,write', 'fragment'], [$query['key'], $query['scope'], $query['callback_method']]);
        self::assertStringStartsWith('https://api.controleonline.com/integrations/trello/oauth/callback?state=', $query['return_url']);
        $state = McpTrelloClient::verifyState($return['state']);
        self::assertSame(['company' => 7, 'people' => 3, 'nonce' => $this->store['TRELLO']['STATE_NONCE']], $state);
        self::assertNull(McpTrelloClient::verifyState($return['state'], time() + 3600));
        self::assertNull(McpTrelloClient::verifyState($return['state'], time() - 60), 'a state from the future is refused');
        self::assertNull(McpTrelloClient::verifyState(str_replace('7.3.', '8.3.', $return['state'])));

        $company = $this->createMock(People::class);
        self::assertTrue($client->consumeState($company, $state['nonce']));
        self::assertFalse($client->consumeState($company, $state['nonce']), 'a state is used only once');
    }

    public function testNewConnectLinkInvalidatesThePreviousOne(): void
    {
        $client = $this->client();
        $company = $this->createMock(People::class);
        $company->method('getId')->willReturn(7);
        $first = McpTrelloClient::verifyState(self::stateOf($client->authorizeUrl($company, 3)));
        $second = McpTrelloClient::verifyState(self::stateOf($client->authorizeUrl($company, 3)));

        self::assertFalse($client->consumeState($company, $first['nonce']));
        self::assertTrue($client->consumeState($company, $second['nonce']));
    }

    private static function stateOf(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        parse_str((string) parse_url($query['return_url'], PHP_URL_QUERY), $return);

        return $return['state'];
    }

    public function testConnectKeepsTokenPendingAndActiveTokenUntouched(): void
    {
        $this->responses[] = ['status' => 200, 'body' => ['id' => 'm', 'username' => 'ana', 'fullName' => 'Ana']];
        $client = $this->client();
        $member = $client->connect($this->createMock(People::class), str_repeat('a', 64), 3);

        self::assertSame(['member' => 'ana', 'name' => 'Ana'], $member);
        self::assertSame('https://api.trello.com/1/members/me', $this->calls[0][1]);
        self::assertSame(['companytoken', 'kim'], [$this->store['TRELLO']['TOKEN'], $this->store['TRELLO']['MEMBER']]);
        self::assertSame([str_repeat('a', 64), 'ana', '3'], [$this->store['TRELLO']['PENDING_TOKEN'], $this->store['TRELLO']['PENDING_MEMBER'], $this->store['TRELLO']['PENDING_PEOPLE']]);

        $this->expectException(\InvalidArgumentException::class);
        $client->connect($this->createMock(People::class), 'bad token', 3);
    }

    /** @return array<string, array<string, string>> */
    private static function pending(int $at): array
    {
        return ['TRELLO' => ['TOKEN' => 'old', 'MEMBER' => 'kim', 'PENDING_TOKEN' => 'newtoken', 'PENDING_MEMBER' => 'ana', 'PENDING_PEOPLE' => '3', 'PENDING_AT' => (string) $at]];
    }

    public function testOnlyThePersonWhoStartedCanConfirmTheExpectedMember(): void
    {
        $company = $this->createMock(People::class);
        foreach ([[4, 'ana', time()], [3, 'kim', time()], [3, 'ana', time() - 3600]] as [$people, $member, $at]) {
            $client = $this->client(self::pending($at));
            try {
                $client->confirm($company, $people, $member);
                self::fail("confirm must be refused for people {$people}, member {$member}");
            } catch (\InvalidArgumentException) {
                self::assertSame('old', $this->store['TRELLO']['TOKEN']);
            }
        }

        $result = $this->tools(true, $this->client(self::pending(time())))->call('trello_confirm_connection', ['company_id' => 7, 'member' => 'ANA'], false);
        self::assertSame(['connected' => true, 'member' => 'ana'], $result);
        self::assertSame(['newtoken', 'ana', ''], [$this->store['TRELLO']['TOKEN'], $this->store['TRELLO']['MEMBER'], $this->store['TRELLO']['PENDING_TOKEN']]);
    }

    public function testWebhookSignature(): void
    {
        $body = '{"action":{}}';
        $url = McpTrelloClient::webhookUrl(7, self::KEY);
        $signature = base64_encode(hash_hmac('sha1', $body . $url, 'appsecret', true));

        self::assertTrue(McpTrelloClient::validWebhookSignature($body, $url, $signature));
        self::assertFalse(McpTrelloClient::validWebhookSignature($body, McpTrelloClient::webhookUrl(8, self::KEY), $signature));
        self::assertFalse(McpTrelloClient::validWebhookSignature($body . ' ', $url, $signature));
        self::assertFalse(McpTrelloClient::validWebhookSignature($body, $url, ''));
    }
}
