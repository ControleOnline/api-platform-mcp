<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\McpCompanyScopeProviderInterface;
use ControleOnline\Service\McpPlatformAdminAwareInterface;
use ControleOnline\Service\McpServerService;
use ControleOnline\Service\McpWikiTools;
use PHPUnit\Framework\TestCase;

/** MediaWiki gateway of the MCP (app-community#1805). */
final class McpWikiToolsTest extends TestCase
{
    /** @var list<array{method: string, url: string, params: array<string, mixed>}> */
    private array $calls = [];
    /** @var list<callable(string, array<string, mixed>): ?array{status: int, body: mixed}> */
    private array $handlers = [];

    protected function setUp(): void
    {
        $_SERVER['MEDIAWIKI_USER'] = 'Bot@mcp';
        $_SERVER['MEDIAWIKI_PASSWORD'] = 'secret-pass';
        unset($_SERVER['MEDIAWIKI_API_URL']);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['MEDIAWIKI_USER'], $_SERVER['MEDIAWIKI_PASSWORD'], $_SERVER['MEDIAWIKI_API_URL']);
    }

    public function testSearchLogsInOnceAndAssertsTheUser(): void
    {
        $this->handlers[] = fn (string $m, array $p) => ($p['list'] ?? '') === 'search'
            ? self::ok(['query' => ['searchinfo' => ['totalhits' => 1], 'search' => [
                ['title' => 'Manager/Pedidos', 'snippet' => 'Os <span class="searchmatch">pedidos</span> &amp; mais', 'timestamp' => '2026-01-01T00:00:00Z', 'size' => 10],
            ]]])
            : null;
        $tools = $this->tools();

        $result = $tools->call(McpWikiTools::SEARCH, ['query' => 'pedidos']);
        $tools->call(McpWikiTools::SEARCH, ['query' => 'pedidos']);

        self::assertSame(1, $result['total']);
        self::assertSame('Os pedidos & mais', $result['pages'][0]['snippet']);
        self::assertCount(1, array_filter($this->calls, static fn ($c) => ($c['params']['action'] ?? '') === 'login'));
        $search = array_values(array_filter($this->calls, static fn ($c) => ($c['params']['list'] ?? '') === 'search'));
        self::assertSame('user', $search[0]['params']['assert']);
        self::assertSame('https://wiki.controleonline.com/api.php', $search[0]['url']);
    }

    public function testGetPageReturnsRevisionAndText(): void
    {
        $this->handlers[] = fn (string $m, array $p) => ($p['prop'] ?? '') === 'revisions|info|categories'
            ? self::ok(self::pageBody(42, 'Hello'))
            : null;

        $page = $this->tools()->call(McpWikiTools::GET, ['title' => 'Manager/Pedidos']);

        self::assertTrue($page['exists']);
        self::assertSame(42, $page['revision_id']);
        self::assertSame('Hello', $page['text']);
        self::assertSame(['Manager'], $page['categories']);
    }

    public function testListNeedsExactlyOneFilter(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->tools()->call(McpWikiTools::LIST, ['prefix' => 'A', 'category' => 'B']);
    }

    public function testListByCategoryStripsLocalizedPrefix(): void
    {
        $this->handlers[] = fn (string $m, array $p) => ($p['list'] ?? '') === 'categorymembers'
            ? self::ok(['query' => ['categorymembers' => [['title' => 'A'], ['title' => 'B']]]])
            : null;

        $result = $this->tools()->call(McpWikiTools::LIST, ['category' => 'Categoria:Manager']);

        self::assertSame(['A', 'B'], $result['titles']);
        $call = array_values(array_filter($this->calls, static fn ($c) => ($c['params']['list'] ?? '') === 'categorymembers'))[0];
        self::assertSame('Category:Manager', $call['params']['cmtitle']);
    }

    public function testEditRefusesToOverwriteWithoutBaseRevision(): void
    {
        $this->handlers[] = fn (string $m, array $p) => ($p['prop'] ?? '') === 'revisions|info' ? self::ok(self::pageBody(42)) : null;

        try {
            $this->tools()->call(McpWikiTools::EDIT, ['title' => 'P', 'text' => 'x', 'summary' => 's']);
            self::fail('Expected refusal');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('base_revision_id', $e->getMessage());
        }
        self::assertSame([], array_filter($this->calls, static fn ($c) => ($c['params']['action'] ?? '') === 'edit'));
    }

    public function testEditRefusesWhenThePageChangedSinceTheBaseRevision(): void
    {
        $this->handlers[] = fn (string $m, array $p) => ($p['prop'] ?? '') === 'revisions|info' ? self::ok(self::pageBody(43)) : null;

        $this->expectExceptionMessage('changed since base_revision_id');
        $this->tools()->call(McpWikiTools::EDIT, ['title' => 'P', 'text' => 'x', 'summary' => 's', 'base_revision_id' => 42]);
    }

    public function testEditOnTheCurrentRevisionSendsBaseRevisionAndPrefixedSummary(): void
    {
        $this->handlers[] = fn (string $m, array $p) => ($p['prop'] ?? '') === 'revisions|info' ? self::ok(self::pageBody(42)) : null;
        $this->handlers[] = fn (string $m, array $p) => ($p['action'] ?? '') === 'edit'
            ? self::ok(['edit' => ['result' => 'Success', 'title' => 'P', 'oldrevid' => 42, 'newrevid' => 44]])
            : null;

        $result = $this->tools()->call(McpWikiTools::EDIT, ['title' => 'P', 'text' => 'x', 'summary' => 'fix', 'base_revision_id' => 42]);

        self::assertSame(44, $result['revision_id']);
        $edit = array_values(array_filter($this->calls, static fn ($c) => ($c['params']['action'] ?? '') === 'edit'))[0];
        self::assertSame('POST', $edit['method']);
        self::assertSame(42, $edit['params']['baserevid']);
        self::assertSame(1, $edit['params']['nocreate']);
        self::assertSame('[MCP] fix', $edit['params']['summary']);
        self::assertSame('csrf+\\', $edit['params']['token']);
        self::assertSame('user', $edit['params']['assert']);
    }

    public function testNewPageIsCreatedOnlyIfItStillDoesNotExist(): void
    {
        $this->handlers[] = fn (string $m, array $p) => ($p['prop'] ?? '') === 'revisions|info'
            ? self::ok(['query' => ['pages' => ['-1' => ['title' => 'P', 'missing' => '']]]])
            : null;
        $this->handlers[] = fn (string $m, array $p) => ($p['action'] ?? '') === 'edit'
            ? self::ok(['edit' => ['result' => 'Success', 'title' => 'P', 'new' => '', 'newrevid' => 1]])
            : null;

        $result = $this->tools()->call(McpWikiTools::EDIT, ['title' => 'P', 'text' => 'x', 'summary' => 's']);

        self::assertTrue($result['created']);
        $edit = array_values(array_filter($this->calls, static fn ($c) => ($c['params']['action'] ?? '') === 'edit'))[0];
        self::assertSame(1, $edit['params']['createonly']);
        self::assertArrayNotHasKey('baserevid', $edit['params']);
    }

    public function testExpiredSessionLogsInAgainAndRetriesOnce(): void
    {
        $expired = true;
        $this->handlers[] = function (string $m, array $p) use (&$expired) {
            if (($p['list'] ?? '') !== 'search') {
                return null;
            }
            if ($expired) {
                $expired = false;

                return self::ok(['error' => ['code' => 'assertuserfailed']]);
            }

            return self::ok(['query' => ['search' => []]]);
        };

        $result = $this->tools()->call(McpWikiTools::SEARCH, ['query' => 'x']);

        self::assertSame([], $result['pages']);
        self::assertCount(2, array_filter($this->calls, static fn ($c) => ($c['params']['action'] ?? '') === 'login'));
    }

    public function testFailedLoginDoesNotLeakTheCredential(): void
    {
        $this->handlers[] = fn (string $m, array $p) => ($p['action'] ?? '') === 'login'
            ? self::ok(['login' => ['result' => 'Failed', 'reason' => 'Bot@mcp / secret-pass is wrong']])
            : null;

        try {
            $this->tools()->call(McpWikiTools::SEARCH, ['query' => 'x']);
            self::fail('Expected failure');
        } catch (\RuntimeException $e) {
            self::assertSame('Wiki login failed', $e->getMessage());
        }
    }

    public function testRefusesAnInsecureApiUrl(): void
    {
        $_SERVER['MEDIAWIKI_API_URL'] = 'http://wiki.controleonline.com/api.php';

        $this->expectExceptionMessage('https');
        $this->tools()->call(McpWikiTools::SEARCH, ['query' => 'x']);
    }

    public function testUnavailableWikiReportsOnlyTheStatus(): void
    {
        $tools = new McpWikiTools(static fn () => ['status' => 0, 'body' => null]);

        $this->expectExceptionMessage('Wiki API unavailable (HTTP 0)');
        $tools->call(McpWikiTools::SEARCH, ['query' => 'x']);
    }

    public function testNotConfiguredGatewayIsDisabled(): void
    {
        unset($_SERVER['MEDIAWIKI_PASSWORD']);
        putenv('MEDIAWIKI_PASSWORD');

        self::assertFalse(McpWikiTools::enabled());
    }

    public function testServerOffersTheWikiOnlyToTheSuperAdmin(): void
    {
        $tools = $this->tools();
        $names = static fn (McpServerService $s): array => array_column(
            $s->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'],
            'name',
        );

        self::assertNotContains(McpWikiTools::SEARCH, $names(new McpServerService(true, self::scope(false), null, null, $tools)));
        self::assertNotContains(McpWikiTools::SEARCH, $names(new McpServerService(true, null, null, null, $tools)));

        $readOnly = $names(new McpServerService(true, self::scope(true), null, null, $tools));
        self::assertContains(McpWikiTools::SEARCH, $readOnly);
        self::assertContains(McpWikiTools::GET, $readOnly);
        self::assertNotContains(McpWikiTools::EDIT, $readOnly);

        $denied = (new McpServerService(true, self::scope(false), null, null, $tools))->handle(['jsonrpc' => '2.0', 'id' => 2,
            'method' => 'tools/call', 'params' => ['name' => McpWikiTools::SEARCH, 'arguments' => ['query' => 'x']]]);
        self::assertSame(-32601, $denied['error']['code']);
        self::assertSame([], $this->calls);
    }

    public function testServerRefusesWikiWritesInReadOnlyMode(): void
    {
        $response = (new McpServerService(true, self::scope(true), null, null, $this->tools()))->handle(['jsonrpc' => '2.0', 'id' => 3,
            'method' => 'tools/call', 'params' => ['name' => McpWikiTools::EDIT, 'arguments' => ['title' => 'P', 'text' => 'x', 'summary' => 's']]]);

        self::assertSame('Write operations are disabled', $response['error']['message']);
        self::assertSame([], $this->calls);
    }

    public function testServerCallsTheWikiForTheSuperAdmin(): void
    {
        $this->handlers[] = fn (string $m, array $p) => ($p['list'] ?? '') === 'allpages'
            ? self::ok(['query' => ['allpages' => [['title' => 'Manager/A']]]])
            : null;

        $response = (new McpServerService(true, self::scope(true), null, null, $this->tools()))->handle(['jsonrpc' => '2.0', 'id' => 4,
            'method' => 'tools/call', 'params' => ['name' => McpWikiTools::LIST, 'arguments' => ['prefix' => 'Manager/']]]);

        self::assertSame(['titles' => ['Manager/A']], json_decode($response['result']['content'][0]['text'], true));
        self::assertStringNotContainsString('secret-pass', json_encode($response));
    }

    public function testWikiToolsAreRegisteredForDependencyInjection(): void
    {
        $services = (string) file_get_contents(dirname(__DIR__, 2) . '/config/services/services.yaml');

        self::assertStringContainsString('ControleOnline\\Service\\McpWikiTools:', $services);
    }

    private function tools(): McpWikiTools
    {
        return new McpWikiTools(function (string $method, string $url, array $params): array {
            $this->calls[] = ['method' => $method, 'url' => $url, 'params' => $params];
            foreach ($this->handlers as $handler) {
                $response = $handler($method, $params);
                if ($response !== null) {
                    return $response;
                }
            }

            return match (true) {
                ($params['type'] ?? '') === 'login' => self::ok(['query' => ['tokens' => ['logintoken' => 'lt']]]),
                ($params['action'] ?? '') === 'login' => self::ok(['login' => ['result' => 'Success']]),
                ($params['type'] ?? '') === 'csrf' => self::ok(['query' => ['tokens' => ['csrftoken' => 'csrf+\\']]]),
                default => self::ok([]),
            };
        });
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private static function ok(array $body): array
    {
        return ['status' => 200, 'body' => $body];
    }

    /** @return array<string, mixed> */
    private static function pageBody(int $revision, string $text = ''): array
    {
        return ['query' => ['pages' => ['7' => [
            'title' => 'Manager/Pedidos',
            'fullurl' => 'https://wiki.controleonline.com/wiki/Manager/Pedidos',
            'categories' => [['title' => 'Categoria:Manager']],
            'revisions' => [['revid' => $revision, 'timestamp' => '2026-01-01T00:00:00Z', 'user' => 'Ana',
                'slots' => ['main' => ['content' => $text]]]],
        ]]]];
    }

    private static function scope(bool $superAdmin): McpCompanyScopeProviderInterface
    {
        return new class ($superAdmin) implements McpCompanyScopeProviderInterface, McpPlatformAdminAwareInterface {
            public function __construct(private readonly bool $superAdmin)
            {
            }

            public function isUnrestricted(): bool
            {
                return $this->superAdmin;
            }

            public function listForCurrentUser(): array
            {
                return [];
            }
        };
    }
}
