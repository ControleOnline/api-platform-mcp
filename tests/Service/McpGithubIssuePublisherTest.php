<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\McpGithubIssuePublisher;
use PHPUnit\Framework\TestCase;

/** Every AI issue in the ControleOnline GitHub: created once, assigned, on the board in Backlog (api-platform-mcp#170). */
final class McpGithubIssuePublisherTest extends TestCase
{
    public function testCreatedOnceAssignedAndOnTheBoardInBacklog(): void
    {
        $github = new FakeGithub();
        $publisher = new McpGithubIssuePublisher($github);

        $opened = $publisher->open('app-community', 'Erro no PDV', fn () => $github('POST', '/repos/ControleOnline/app-community/issues', ['title' => 'Erro no PDV'])['body']);

        self::assertTrue($opened['created']);
        self::assertSame([], $opened['problems']);
        self::assertSame(1, $github->count('POST', '#/issues$#'));
        self::assertSame([['login' => McpGithubIssuePublisher::ASSIGNEE]], $github->issues[0]['assignees']);
        $graphql = $github->graphqlCalls();
        self::assertCount(3, $graphql);
        self::assertSame(['org' => 'ControleOnline', 'number' => 1, 'field' => 'Status'], $graphql[0]['variables']);
        self::assertSame(['project' => 'PVT_1', 'content' => 'I_1900'], $graphql[1]['variables']);
        self::assertSame('O_BACKLOG', $graphql[2]['variables']['option']);
        self::assertStringStartsWith('Assigned to gitleandrohub and added to the board', McpGithubIssuePublisher::report([]));
    }

    public function testBoardFailureKeepsTheIssueAndTheRerunRecoversTheLink(): void
    {
        $github = new FakeGithub();
        $github->boardFails = true;
        $publisher = new McpGithubIssuePublisher($github);
        $create = fn () => $github('POST', '/repos/ControleOnline/app-community/issues', ['title' => 'Erro no PDV'])['body'];

        $first = $publisher->open('app-community', 'Erro no PDV', $create);
        self::assertTrue($first['created']);
        self::assertCount(1, $first['problems']);
        self::assertStringContainsString('Resource not accessible by integration', $first['problems'][0]);
        self::assertStringContainsString('Running the same creation again', McpGithubIssuePublisher::report($first['problems']));

        $github->boardFails = false;
        $second = $publisher->open('app-community', ' erro no pdv', $create);

        self::assertFalse($second['created']);
        self::assertSame($first['issue']['number'], $second['issue']['number']);
        self::assertSame([], $second['problems']);
        self::assertSame(1, $github->count('POST', '#/issues$#'), 'the rerun reuses the issue');
        self::assertSame(1, $github->count('POST', '#/assignees$#'), 'the assignee is not sent again');
    }

    public function testAssigneeDroppedByGithubIsReported(): void
    {
        $github = new FakeGithub();
        $github->dropsAssignee = true;
        $issue = $github('POST', '/repos/ControleOnline/ui-crm/issues', ['title' => 'X'])['body'];

        $problems = (new McpGithubIssuePublisher($github))->publish('ui-crm', $issue);

        self::assertSame(['not assigned to gitleandrohub (HTTP 201)'], $problems);
    }

    public function testMissingBacklogOptionIsReportedWithoutAddingTheItem(): void
    {
        $github = new FakeGithub();
        $github->backlogMissing = true;
        $issue = $github('POST', '/repos/ControleOnline/ui-crm/issues', ['title' => 'X'])['body'];

        $problems = (new McpGithubIssuePublisher($github))->publish('ui-crm', $issue);

        self::assertCount(1, $problems);
        self::assertStringContainsString('"Backlog" was not found', $problems[0]);
        self::assertCount(1, $github->graphqlCalls());
    }

    public function testOnlyAControleOnlineGithubManagerIsCovered(): void
    {
        $github = ['manager' => 'github', 'settings' => ['OWNER' => 'controleonline', 'REPO' => 'app-community', 'TOKEN' => 't']];

        self::assertSame('app-community', McpGithubIssuePublisher::organizationRepository($github));
        self::assertSame('ui-crm', McpGithubIssuePublisher::organizationRepository($github, 'ui-crm'));
        self::assertNull(McpGithubIssuePublisher::organizationRepository(['manager' => 'github', 'settings' => ['OWNER' => 'acme', 'REPO' => 'erp']]));
        self::assertNull(McpGithubIssuePublisher::organizationRepository(['manager' => 'jira', 'settings' => ['OWNER' => 'ControleOnline']]));
    }
}
