<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\ConfigService;
use ControleOnline\Service\McpHandoffReviewRoutine;
use ControleOnline\Service\McpTicketManager;
use PHPUnit\Framework\TestCase;

/** Weekly review of the conversations handed to a person (app-community#1818). */
final class McpHandoffReviewRoutineTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER['GITHUB_ISSUES_TOKEN'] = 't';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['GITHUB_ISSUES_TOKEN']);
    }

    public function testParsesTheAnswerEvenInsideACodeFence(): void
    {
        $review = McpHandoffReviewRoutine::parse("```json\n{\"wiki\":[{\"title\":\"Como emitir NFS-e\",\"action\":\"create\",\"reason\":\"3 clientes\",\"tasks\":[81,82]},{\"title\":\"\"}],\"ai\":[]}\n```");

        self::assertCount(1, $review['wiki']);
        self::assertSame([], $review['ai']);
    }

    public function testAnswerWithoutJsonFails(): void
    {
        $this->expectException(\RuntimeException::class);
        McpHandoffReviewRoutine::parse('Não encontrei nada.');
    }

    public function testIssueBodiesListTheSuggestionsWithTheirTickets(): void
    {
        $wiki = McpHandoffReviewRoutine::wikiBody([['title' => 'Editar contato no CRM', 'action' => 'improve', 'reason' => 'passo a passo confuso', 'tasks' => [90]]], 4);
        $ai = McpHandoffReviewRoutine::aiBody([['title' => 'Não pedir confirmação do que ele já pediu', 'reason' => 'irritou o super admin', 'tasks' => []]], 4);

        self::assertStringContainsString('dos 4 chamados', $wiki);
        self::assertStringContainsString('- [ ] **Melhorar: Editar contato no CRM**: passo a passo confuso (chamados 90)', $wiki);
        self::assertStringContainsString('- [ ] **Não pedir confirmação do que ele já pediu**: irritou o super admin', $ai);
        self::assertStringNotContainsString('(chamados', $ai);
    }

    public function testIsAMaintenanceRoutine(): void
    {
        self::assertContains('ControleOnline\Service\MaintenanceRoutineInterface', class_implements(McpHandoffReviewRoutine::class));
    }

    /** api-platform-mcp#170: the weekly review issue on the platform GitHub gets the chat treatment. */
    public function testPlatformGithubIssueIsAssignedAndOnTheBoard(): void
    {
        $github = new FakeGithub();
        [$url, $warnings] = $this->open($github, null, 'IA: melhorias (01/01 a 07/01/2027)');

        self::assertSame('https://github.com/ControleOnline/app-community/issues/1900', $url);
        self::assertSame([], $warnings);
        self::assertSame([['login' => 'gitleandrohub']], $github->issues[0]['assignees']);
        self::assertCount(3, $github->graphqlCalls());
    }

    /** Partial failure: the issue is kept and the error recorded; the next run with the same title recovers the link. */
    public function testBoardFailureIsRecordedAndTheRerunRecoversTheSameIssue(): void
    {
        $github = new FakeGithub();
        $github->boardFails = true;
        [$url, $warnings] = $this->open($github, null, 'Wiki: artigos (01/01 a 07/01/2027)');

        self::assertSame('https://github.com/ControleOnline/app-community/issues/1900', $url);
        self::assertCount(1, $warnings);
        self::assertStringContainsString($url . ': not added to the board', $warnings[0]);

        $github->boardFails = false;
        [$again, $warnings] = $this->open($github, null, 'Wiki: artigos (01/01 a 07/01/2027)');

        self::assertSame($url, $again);
        self::assertSame([], $warnings);
        self::assertSame(1, $github->count('POST', '#/issues$#'));
    }

    /** A ControleOnline GitHub as the company ticket manager goes through the same treatment. */
    public function testControleOnlineGithubManagerIsPublished(): void
    {
        $github = new FakeGithub();
        $target = ['manager' => 'github', 'settings' => ['TOKEN' => 'company', 'OWNER' => 'ControleOnline', 'REPO' => 'app-community']];
        [$url, $warnings] = $this->open($github, $target, 'IA: melhorias', $github->ticketManagerHttp());

        self::assertSame('https://github.com/ControleOnline/app-community/issues/1900', $url);
        self::assertSame([], $warnings);
        self::assertSame([['login' => 'gitleandrohub']], $github->issues[0]['assignees']);
    }

    /** Jira, Trello and Notion are never diverted to GitHub. */
    public function testJiraManagerIsNotDivertedToGithub(): void
    {
        $github = new FakeGithub();
        $target = ['manager' => 'jira', 'settings' => ['BASE_URL' => 'https://empresa.atlassian.net', 'EMAIL' => 'a', 'API_TOKEN' => 't', 'PROJECT_KEY' => 'SUP']];
        [$url, $warnings] = $this->open($github, $target, 'IA: melhorias',
            static fn () => ['status' => 201, 'body' => ['key' => 'SUP-7']]);

        self::assertSame('https://empresa.atlassian.net/browse/SUP-7', $url);
        self::assertSame([], $warnings);
        self::assertSame([], $github->calls);
    }

    /**
     * Runs the private openIssue of a routine built without Doctrine (the run() query needs the host app).
     *
     * @param array{manager: string, settings: array<string, string>}|null $target
     * @return array{0: string, 1: list<string>}
     */
    private function open(FakeGithub $github, ?array $target, string $title, ?callable $managerHttp = null): array
    {
        $routine = (new \ReflectionClass(McpHandoffReviewRoutine::class))->newInstanceWithoutConstructor();
        $manager = new McpTicketManager($this->createStub(ConfigService::class), $managerHttp ?? static fn () => ['status' => 500, 'body' => []]);

        return (function () use ($github, $target, $title, $manager): array {
            if (!isset($this->ticketManager)) {
                $this->ticketManager = $manager;
            }
            $this->github = $github;
            $this->target = $target;
            $this->warnings = [];
            $url = $this->openIssue($title, 'corpo');

            return [$url, $this->warnings];
        })->call($routine);
    }
}
