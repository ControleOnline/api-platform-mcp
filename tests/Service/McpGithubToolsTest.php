<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\McpGithubClient;
use ControleOnline\Service\McpGithubTools;
use ControleOnline\Service\McpServerService;
use ControleOnline\Service\PeopleRoleService;
use PHPUnit\Framework\TestCase;

/** GitHub of ControleOnline as MCP tools of the super admin (app-community#1878). */
final class McpGithubToolsTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER['GITHUB_ISSUES_TOKEN'] = 't';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['GITHUB_ISSUES_TOKEN']);
    }

    public function testOnlyControleOnlineRepositories(): void
    {
        self::assertTrue(McpGithubClient::allowedRepository('app-community'));
        self::assertTrue(McpGithubClient::allowedRepository('lave-go'));
        self::assertFalse(McpGithubClient::allowedRepository('../other/repo'));
        self::assertFalse(McpGithubClient::allowedRepository('other/repo'));
        self::assertFalse(McpGithubClient::allowedRepository(''));
    }

    public function testNothingIsCreatedWithoutConfirmation(): void
    {
        $calls = 0;
        $tools = $this->tools(function () use (&$calls) {
            $calls++;

            return ['status' => 201, 'body' => ['number' => 1]];
        });

        self::assertStringStartsWith('NOT CREATED', $tools->call(McpGithubTools::CREATE, ['title' => 'Erro', 'body' => 'D', 'confirm' => false], true));
        self::assertStringStartsWith('NOT SENT', $tools->call(McpGithubTools::COMMENT, ['repository' => 'ui-crm', 'number' => 3, 'body' => 'x', 'confirm' => false], true));
        self::assertSame(0, $calls);
    }

    public function testConfirmedIssueIsCreatedOnceWithRealLineBreaks(): void
    {
        $request = null;
        $tools = $this->tools(function (string $method, string $path, array $payload) use (&$request) {
            if ($method === 'GET') {
                return ['status' => 200, 'body' => []];
            }
            if ($path === '/graphql') {
                return self::board($payload);
            }
            $request = [$method, $path, $payload];

            return ['status' => 201, 'body' => ['number' => 1790, 'node_id' => 'I_1790', 'html_url' => 'https://github.com/ControleOnline/ui-crm/issues/1790']];
        });

        $result = $tools->call(McpGithubTools::CREATE, ['repository' => 'ui-crm', 'title' => 'Botão', 'body' => '- a.\n- b.', 'confirm' => true], true);

        self::assertSame('OK: issue #1790 created: https://github.com/ControleOnline/ui-crm/issues/1790. Added to the board "Controle Online" in Backlog.', $result);
        self::assertSame(['POST', '/repos/ControleOnline/ui-crm/issues'], [$request[0], $request[1]]);
        self::assertStringStartsWith("- a.\n- b.\n\n---\nAberta por Luiz pelo MCP", $request[2]['body']);
    }

    /** api-platform-mcp#170: the created issue goes to Project 1 "Controle Online" with Status = Backlog. */
    public function testCreatedIssueIsAddedToTheBoardInBacklog(): void
    {
        $graphql = [];
        $tools = $this->tools(function (string $method, string $path, array $payload) use (&$graphql) {
            if ($method === 'GET') {
                return ['status' => 200, 'body' => []];
            }
            if ($path === '/graphql') {
                $graphql[] = $payload;

                return self::board($payload);
            }

            return ['status' => 201, 'body' => ['number' => 1875, 'node_id' => 'I_1875', 'html_url' => 'u']];
        });

        $result = $tools->call(McpGithubTools::CREATE, ['title' => 'Erro', 'body' => 'D', 'confirm' => true], true);

        self::assertStringEndsWith('Added to the board "Controle Online" in Backlog.', $result);
        self::assertCount(3, $graphql);
        self::assertSame(['org' => 'ControleOnline', 'number' => 1, 'field' => 'Status'], $graphql[0]['variables']);
        self::assertStringContainsString('addProjectV2ItemById', $graphql[1]['query']);
        self::assertSame(['project' => 'PVT_1', 'content' => 'I_1875'], $graphql[1]['variables']);
        self::assertStringContainsString('updateProjectV2ItemFieldValue', $graphql[2]['query']);
        self::assertSame(['project' => 'PVT_1', 'item' => 'PVTI_1', 'field' => 'F_STATUS', 'option' => 'O_BACKLOG'], $graphql[2]['variables']);
    }

    public function testBoardFailureIsReportedAndTheIssueIsKept(): void
    {
        $posts = 0;
        $tools = $this->tools(function (string $method, string $path) use (&$posts) {
            if ($method === 'GET') {
                return ['status' => 200, 'body' => []];
            }
            if ($path === '/graphql') {
                return ['status' => 200, 'body' => ['data' => null, 'errors' => [['message' => 'Resource not accessible by integration']]]];
            }
            $posts++;

            return ['status' => 201, 'body' => ['number' => 1876, 'node_id' => 'I_1876', 'html_url' => 'https://github.com/ControleOnline/app-community/issues/1876']];
        });

        $result = $tools->call(McpGithubTools::CREATE, ['title' => 'Erro', 'body' => 'D', 'confirm' => true], true);

        self::assertSame(1, $posts);
        self::assertStringStartsWith('OK: issue #1876 created: https://github.com/ControleOnline/app-community/issues/1876. WARNING: the issue was NOT added', $result);
        self::assertStringContainsString('Resource not accessible by integration', $result);
        self::assertStringContainsString('added to the board by hand', $result);
    }

    public function testMissingBacklogOptionIsReportedWithoutAddingTheItem(): void
    {
        $graphql = 0;
        $tools = $this->tools(function (string $method, string $path, array $payload) use (&$graphql) {
            if ($path === '/graphql') {
                $graphql++;
                $board = self::board($payload);
                $board['body']['data']['organization']['projectV2']['field']['options'] = [['id' => 'O_READY', 'name' => 'Ready']];

                return $board;
            }

            return $method === 'GET' ? ['status' => 200, 'body' => []] : ['status' => 201, 'body' => ['number' => 7, 'node_id' => 'I_7', 'html_url' => 'u']];
        });

        $result = $tools->call(McpGithubTools::CREATE, ['title' => 'Erro', 'body' => 'D', 'confirm' => true], true);

        self::assertStringContainsString('WARNING: the issue was NOT added', $result);
        self::assertStringContainsString('"Backlog" was not found', $result);
        self::assertSame(1, $graphql);
    }

    public function testSameIssueIsNotCreatedTwice(): void
    {
        $posts = 0;
        $tools = $this->tools(function (string $method) use (&$posts) {
            if ($method === 'GET') {
                return ['status' => 200, 'body' => [['number' => 1816, 'title' => 'Análise de conversas',
                    'html_url' => 'https://github.com/ControleOnline/app-community/issues/1816', 'created_at' => gmdate('Y-m-d\TH:i:s\Z')]]];
            }
            $posts++;

            return ['status' => 201, 'body' => ['number' => 1817]];
        });

        $result = $tools->call(McpGithubTools::CREATE, ['title' => 'análise de conversas ', 'body' => 'B', 'confirm' => true], true);

        self::assertSame('ALREADY EXISTS (not created again): issue #1816: https://github.com/ControleOnline/app-community/issues/1816', $result);
        self::assertSame(0, $posts);
    }

    public function testCountsOpenIssuesAndPullRequestsOfTheOrganization(): void
    {
        $paths = [];
        $tools = $this->tools(function (string $method, string $path) use (&$paths) {
            $paths[] = $path;

            return ['status' => 200, 'body' => ['total_count' => 42, 'items' => [['number' => 1789, 'title' => 'X',
                'repository_url' => 'https://api.github.com/repos/ControleOnline/app-community', 'html_url' => 'u']]]];
        });

        $issues = $tools->call(McpGithubTools::ISSUES, [], true);
        self::assertSame(42, $issues['total']);
        self::assertSame('app-community', $issues['latest'][0]['repository']);
        self::assertStringContainsString('q=is%3Aissue+is%3Aopen+org%3AControleOnline', $paths[0]);

        $tools->call(McpGithubTools::PULLS, ['state' => 'merged', 'repository' => 'api-platform-mcp'], true);
        self::assertStringContainsString('q=is%3Apr+is%3Amerged+repo%3AControleOnline%2Fapi-platform-mcp', $paths[1]);
    }

    public function testOnePullRequestAndOneIssueWithComments(): void
    {
        $tools = $this->tools(fn (string $method, string $path) => match (true) {
            str_contains($path, '/pulls/') => ['status' => 200, 'body' => ['number' => 9, 'title' => 'PR', 'state' => 'closed', 'merged' => true,
                'head' => ['ref' => 'task-9'], 'base' => ['ref' => 'dev'], 'html_url' => 'p']],
            str_ends_with($path, '/comments?per_page=100') => ['status' => 200, 'body' => [['body' => 'c1', 'user' => ['login' => 'a']], ['body' => 'c2', 'user' => ['login' => 'b']]]],
            default => ['status' => 200, 'body' => ['number' => 1878, 'title' => 'MCP', 'state' => 'open', 'body' => 'B', 'html_url' => 'i']],
        });

        $pr = $tools->call(McpGithubTools::PULLS, ['repository' => 'api-platform-mcp', 'number' => 9], true);
        self::assertTrue($pr['merged']);
        self::assertSame('task-9', $pr['head']);

        $issue = $tools->call(McpGithubTools::ISSUE, ['repository' => 'app-community', 'number' => 1878], true);
        self::assertSame('MCP', $issue['title']);
        self::assertSame(['c1', 'c2'], array_column($issue['latest_comments'], 'text'));
    }

    public function testOnlyTheSuperAdminAndWritesFollowThePolicy(): void
    {
        $names = array_column($this->tools(fn () => [])->definitions(true), 'name');
        self::assertSame([McpGithubTools::ISSUES, McpGithubTools::ISSUE, McpGithubTools::PULLS, McpGithubTools::CREATE, McpGithubTools::COMMENT], $names);
        self::assertSame([McpGithubTools::ISSUES, McpGithubTools::ISSUE, McpGithubTools::PULLS], array_column($this->tools(fn () => [])->definitions(false), 'name'));

        $other = $this->tools(fn () => [], false);
        self::assertSame([], $other->definitions(true));
        $this->expectException(\InvalidArgumentException::class);
        $other->call(McpGithubTools::ISSUES, [], true);
    }

    public function testServedByTheMcpServerAndHiddenWithoutToken(): void
    {
        $server = new McpServerService(false, null, null, null, [$this->tools(fn () => ['status' => 200, 'body' => ['total_count' => 0, 'items' => []]])]);
        $result = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => McpGithubTools::ISSUES, 'arguments' => []]])['result'];
        self::assertFalse($result['isError']);
        self::assertSame(0, json_decode($result['content'][0]['text'], true)['total']);

        unset($_SERVER['GITHUB_ISSUES_TOKEN']);
        putenv('GITHUB_ISSUES_TOKEN');
        self::assertSame([], $this->tools(fn () => [])->definitions(true));
    }

    /**
     * Fake GitHub GraphQL of Project 1 "Controle Online".
     *
     * @param array<string, mixed> $payload
     * @return array{status: int, body: array<mixed>}
     */
    private static function board(array $payload): array
    {
        $query = (string) ($payload['query'] ?? '');

        return ['status' => 200, 'body' => ['data' => match (true) {
            str_contains($query, 'addProjectV2ItemById') => ['addProjectV2ItemById' => ['item' => ['id' => 'PVTI_1']]],
            str_contains($query, 'updateProjectV2ItemFieldValue') => ['updateProjectV2ItemFieldValue' => ['projectV2Item' => ['id' => 'PVTI_1']]],
            default => ['organization' => ['projectV2' => ['id' => 'PVT_1', 'field' => ['id' => 'F_STATUS',
                'options' => [['id' => 'O_READY', 'name' => 'Ready'], ['id' => 'O_BACKLOG', 'name' => 'Backlog']]]]]],
        }]];
    }

    private function tools(callable $http, bool $superAdmin = true): McpGithubTools
    {
        $people = $this->createStub(People::class);
        $people->method('getName')->willReturn('Luiz');
        $roles = $this->createStub(PeopleRoleService::class);
        $roles->method('getCurrentPeople')->willReturn($people);
        $roles->method('isSuperAdmin')->willReturn($superAdmin);

        return new McpGithubTools($roles, null, $http);
    }
}
