<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\McpGithubClient;
use ControleOnline\Service\McpGithubTools;
use ControleOnline\Service\McpServerService;
use ControleOnline\Service\McpTicketManager;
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
        $github = new FakeGithub();
        $tools = $this->tools($github);

        $result = $tools->call(McpGithubTools::CREATE, ['repository' => 'ui-crm', 'title' => 'Botão', 'body' => '- a.\n- b.', 'confirm' => true], true);

        self::assertSame('OK: issue #1900 created: https://github.com/ControleOnline/ui-crm/issues/1900. Assigned to gitleandrohub and added '
            . 'to the board "Controle Online" in Backlog.', $result);
        $post = array_values(array_filter($github->calls, static fn ($c) => $c[0] === 'POST' && str_ends_with($c[1], '/issues')))[0];
        self::assertSame('/repos/ControleOnline/ui-crm/issues', $post[1]);
        self::assertStringStartsWith("- a.\n- b.\n\n---\nAberta por Luiz pelo MCP", $post[2]['body']);
    }

    /** api-platform-mcp#170: a board failure is reported, the issue is kept, and the same call recovers the link. */
    public function testBoardFailureIsReportedAndTheSameCallRecoversIt(): void
    {
        $github = new FakeGithub();
        $github->boardFails = true;
        $tools = $this->tools($github);
        $args = ['title' => 'Erro', 'body' => 'D', 'confirm' => true];

        $first = $tools->call(McpGithubTools::CREATE, $args, true);
        self::assertStringStartsWith('OK: issue #1900 created: https://github.com/ControleOnline/app-community/issues/1900. WARNING: the issue was kept', $first);
        self::assertStringContainsString('Resource not accessible by integration', $first);

        $github->boardFails = false;
        $second = $tools->call(McpGithubTools::CREATE, $args, true);
        self::assertSame('ALREADY EXISTS (not created again): issue #1900: https://github.com/ControleOnline/app-community/issues/1900. '
            . 'Assigned to gitleandrohub and added to the board "Controle Online" in Backlog.', $second);
        self::assertSame(1, $github->count('POST', '#/issues$#'));
    }

    public function testSameIssueIsNotCreatedTwice(): void
    {
        $github = new FakeGithub();
        $github->issues = [['number' => 1816, 'node_id' => 'I_1816', 'title' => 'Análise de conversas', 'assignees' => [['login' => 'GitLeandroHub']],
            'html_url' => 'https://github.com/ControleOnline/app-community/issues/1816', 'created_at' => gmdate('Y-m-d\TH:i:s\Z')]];

        $result = $this->tools($github)->call(McpGithubTools::CREATE, ['title' => 'análise de conversas ', 'body' => 'B', 'confirm' => true], true);

        self::assertStringStartsWith('ALREADY EXISTS (not created again): issue #1816: https://github.com/ControleOnline/app-community/issues/1816.', $result);
        self::assertSame(0, $github->count('POST', '#/issues$#'));
        self::assertSame(0, $github->count('POST', '#/assignees$#'));
    }

    /** The company ticket manager is a ControleOnline GitHub (app-community#1819): same treatment as github_create_issue. */
    public function testControleOnlineGithubManagerGetsTheSameTreatment(): void
    {
        $github = new FakeGithub();
        $tools = $this->tools($github, true, ['ai-ticket-manager' => 'github',
            'TICKET_GITHUB' => ['TOKEN' => 'company', 'OWNER' => 'ControleOnline', 'REPO' => 'app-community']]);
        $args = ['title' => 'Erro', 'body' => 'D', 'confirm' => true];

        $first = $tools->call(McpGithubTools::CREATE, $args, true);
        $second = $tools->call(McpGithubTools::CREATE, $args, true);

        self::assertStringStartsWith('OK: issue #1900 created:', $first);
        self::assertStringEndsWith('in Backlog.', $first);
        self::assertStringStartsWith('ALREADY EXISTS (not created again): issue #1900', $second);
        self::assertSame(1, $github->count('POST', '#/issues$#'));
        self::assertSame([['login' => 'gitleandrohub']], $github->issues[0]['assignees']);
    }

    /** Jira (and Trello, Notion) keep their flow: nothing goes to the platform GitHub nor to the board. */
    public function testJiraManagerIsNotDivertedToGithub(): void
    {
        $github = new FakeGithub();
        $jira = [];
        $tools = $this->tools($github, true, ['ai-ticket-manager' => 'jira', 'TICKET_JIRA' => [
            'BASE_URL' => 'https://empresa.atlassian.net', 'EMAIL' => 'a', 'API_TOKEN' => 't', 'PROJECT_KEY' => 'SUP']],
            function (string $method, string $url) use (&$jira) {
                $jira[] = $url;

                return ['status' => 201, 'body' => ['key' => 'SUP-1']];
            });

        $result = $tools->call(McpGithubTools::MANAGER_CREATE, ['title' => 'Erro', 'body' => 'D', 'confirm' => true], true);

        self::assertSame('OK: task SUP-1 created in Jira: https://empresa.atlassian.net/browse/SUP-1', $result);
        self::assertSame(['https://empresa.atlassian.net/rest/api/3/issue'], $jira);
        self::assertSame([], $github->calls);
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
    /** @param array<string, mixed> $configs company configs of the ticket manager (app-community#1819) */
    private function tools(callable $http, bool $superAdmin = true, array $configs = [], ?callable $managerHttp = null): McpGithubTools
    {
        $people = $this->createStub(People::class);
        $people->method('getName')->willReturn('Luiz');
        $roles = $this->createStub(PeopleRoleService::class);
        $roles->method('getCurrentPeople')->willReturn($people);
        $roles->method('isSuperAdmin')->willReturn($superAdmin);

        $manager = null;
        if ($configs !== []) {
            $service = $this->createStub(ConfigService::class);
            $service->method('getConfig')->willReturnCallback(static fn ($people, string $key, bool $json = false) => $configs[$key] ?? null);
            $manager = new McpTicketManager($service, $managerHttp ?? ($http instanceof FakeGithub ? $http->ticketManagerHttp() : null));
        }

        return new McpGithubTools($roles, $manager, $http);
    }
}
