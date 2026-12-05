<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\McpTicketManager;
use PHPUnit\Framework\TestCase;

/** Ticket manager where the AI opens tasks: GitHub, Jira, Trello or Notion (app-community#1819). */
final class McpTicketManagerTest extends TestCase
{
    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
    private array $calls = [];

    private function manager(array $configs, array $response): McpTicketManager
    {
        $service = $this->createMock(ConfigService::class);
        $service->method('getConfig')->willReturnCallback(
            static fn ($people, string $key, bool $json = false) => $configs[$key] ?? null);

        return new McpTicketManager($service, function (string $method, string $url, array $options) use ($response): array {
            $this->calls[] = [$method, $url, $options];

            return $response;
        });
    }

    public function testWithoutChoiceOrCredentialsThePlatformGithubIsKept(): void
    {
        $company = $this->createMock(People::class);
        self::assertNull($this->manager([], [])->configured($company));
        self::assertNull($this->manager(['ai-ticket-manager' => 'jira', 'TICKET_JIRA' => ['BASE_URL' => 'https://x.atlassian.net']], [])->configured($company));
        self::assertNull($this->manager(['ai-ticket-manager' => 'asana'], [])->configured($company));
    }

    public function testJiraCloudIssueWithParagraphs(): void
    {
        $m = $this->manager(['ai-ticket-manager' => 'jira', 'TICKET_JIRA' => [
            'BASE_URL' => 'https://empresa.atlassian.net/', 'EMAIL' => 'ti@empresa.com', 'API_TOKEN' => 't', 'PROJECT_KEY' => 'SUP',
        ]], ['status' => 201, 'body' => ['key' => 'SUP-12']]);
        $target = $m->configured($this->createMock(People::class));

        self::assertSame(['id' => 'SUP-12', 'url' => 'https://empresa.atlassian.net/browse/SUP-12'], $m->create($target, 'Erro no PDV', "Linha 1\n\nLinha 2"));
        [$method, $url, $options] = $this->calls[0];
        self::assertSame(['POST', 'https://empresa.atlassian.net/rest/api/3/issue'], [$method, $url]);
        self::assertSame('Task', $options['json']['fields']['issuetype']['name']);
        self::assertCount(2, $options['json']['fields']['description']['content']);
    }

    public function testJiraOutsideAtlassianIsRefused(): void
    {
        $m = $this->manager(['ai-ticket-manager' => 'jira', 'TICKET_JIRA' => [
            'BASE_URL' => 'http://10.0.0.1', 'EMAIL' => 'a', 'API_TOKEN' => 't', 'PROJECT_KEY' => 'SUP',
        ]], ['status' => 201, 'body' => []]);

        $this->expectException(\InvalidArgumentException::class);
        $m->create($m->configured($this->createMock(People::class)), 'x', 'y');
    }

    public function testTrelloCardAndNotionPage(): void
    {
        $trello = $this->manager(['ai-ticket-manager' => 'trello', 'TICKET_TRELLO' => ['API_KEY' => 'k', 'TOKEN' => 't', 'LIST_ID' => 'L1']],
            ['status' => 200, 'body' => ['idShort' => 7, 'shortUrl' => 'https://trello.com/c/abc']]);
        self::assertSame(['id' => '7', 'url' => 'https://trello.com/c/abc'], $trello->create($trello->configured($this->createMock(People::class)), 'T', 'B'));
        self::assertSame('L1', $this->calls[0][2]['json']['idList']);

        $notion = $this->manager(['ai-ticket-manager' => 'notion', 'TICKET_NOTION' => ['TOKEN' => 't', 'DATABASE_ID' => 'db1', 'TITLE_PROPERTY' => 'Tarefa']],
            ['status' => 200, 'body' => ['id' => 'p1', 'url' => 'https://notion.so/p1']]);
        self::assertSame('https://notion.so/p1', $notion->create($notion->configured($this->createMock(People::class)), 'T', "a\nb")['url']);
        self::assertArrayHasKey('Tarefa', $this->calls[1][2]['json']['properties']);
        self::assertCount(2, $this->calls[1][2]['json']['children']);
    }

    public function testGithubOfTheCompanyAndFailure(): void
    {
        $m = $this->manager(['ai-ticket-manager' => 'github', 'TICKET_GITHUB' => ['TOKEN' => 't', 'OWNER' => 'acme', 'REPO' => 'erp']],
            ['status' => 422, 'body' => []]);
        $this->expectException(\RuntimeException::class);
        try {
            $m->create($m->configured($this->createMock(People::class)), 'T', 'B');
        } finally {
            self::assertSame('https://api.github.com/repos/acme/erp/issues', $this->calls[0][1]);
        }
    }
}
