<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\McpPaperclipTools;
use ControleOnline\Service\McpServerService;
use ControleOnline\Service\PeopleRoleService;
use PHPUnit\Framework\TestCase;

/** Paperclip as MCP tools of the super admin (app-community#1781, #1878). */
final class McpPaperclipToolsTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER['PAPERCLIP_URL'] = 'https://ia.example.test';
        $_SERVER['PAPERCLIP_API_KEY'] = 'k';
        $_SERVER['PAPERCLIP_COMPANY_ID'] = 'c1';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['PAPERCLIP_URL'], $_SERVER['PAPERCLIP_API_KEY'], $_SERVER['PAPERCLIP_COMPANY_ID']);
    }

    public function testListsActiveIssuesBySearch(): void
    {
        $calls = [];
        $tools = $this->tools(function (string $method, string $path, ?array $payload) use (&$calls) {
            $calls[] = [$method, $path];

            return ['status' => 200, 'body' => [['identifier' => 'CON-785', 'title' => 'Header', 'status' => 'todo', 'updatedAt' => '2026-11-20']]];
        });

        $result = json_decode($tools->call(McpPaperclipTools::ISSUES, ['query' => 'app-community#1785'], true), true);

        self::assertSame('CON-785', $result['issues'][0]['issue']);
        self::assertSame('https://ia.example.test/issues/CON-785', $result['issues'][0]['link']);
        self::assertSame('GET', $calls[0][0]);
        self::assertStringStartsWith('/api/companies/c1/issues?', $calls[0][1]);
        self::assertStringContainsString('q=app-community%231785', $calls[0][1]);
        self::assertStringContainsString('status=todo%2Cin_progress%2Cin_review%2Cblocked', $calls[0][1]);
    }

    public function testAgentsStatus(): void
    {
        $tools = $this->tools(fn () => ['status' => 200, 'body' => [
            ['id' => 'a1', 'name' => 'CTO', 'title' => 'Chief', 'status' => 'paused', 'pausedAt' => '2026-12-10'],
            ['id' => 'a2', 'name' => 'Dev', 'status' => 'running', 'lastHeartbeatAt' => '2026-12-10T10:00:00Z'],
        ]]);

        $result = json_decode($tools->call(McpPaperclipTools::AGENTS, [], true), true);

        self::assertSame(['agent' => 'CTO', 'role' => 'Chief', 'status' => 'paused', 'paused_at' => '2026-12-10'], $result['agents'][0]);
        self::assertSame('running', $result['agents'][1]['status']);
    }

    public function testWritesOnlyAfterConfirmation(): void
    {
        $calls = [];
        $tools = $this->tools(function (string $method, string $path, ?array $payload) use (&$calls) {
            $calls[] = [$method, $path, $payload];

            return ['status' => 201, 'body' => ['identifier' => 'CON-900']];
        });

        $draft = $tools->call(McpPaperclipTools::UPDATE, ['issue' => 'con-785', 'status' => 'todo', 'confirm' => false], true);
        self::assertStringStartsWith('NOT CHANGED', $draft);
        self::assertSame([], $calls);

        $tools->call(McpPaperclipTools::UPDATE, ['issue' => 'con-785', 'status' => 'todo', 'confirm' => true], true);
        self::assertSame(['PATCH', '/api/issues/CON-785'], [$calls[0][0], $calls[0][1]]);
        self::assertSame('todo', $calls[0][2]['status']);
        self::assertStringContainsString('Luiz pelo MCP', $calls[0][2]['comment']);

        $created = $tools->call(McpPaperclipTools::CREATE, ['title' => 'T', 'description' => 'D', 'confirm' => true], true);
        self::assertSame('OK: Paperclip issue CON-900 created: https://ia.example.test/issues/CON-900', $created);
    }

    public function testRejectsBadReferencesAndHttpErrors(): void
    {
        $tools = $this->tools(fn () => ['status' => 403, 'body' => ['error' => 'Forbidden']]);

        try {
            $tools->call(McpPaperclipTools::ISSUE, ['issue' => '../../x'], true);
            self::fail('bad reference accepted');
        } catch (\InvalidArgumentException) {
        }
        $this->expectExceptionMessage('Paperclip answered HTTP 403: Forbidden.');
        $tools->call(McpPaperclipTools::RUNS, [], true);
    }

    public function testOnlyTheSuperAdminAndWritesFollowThePolicy(): void
    {
        $names = array_column($this->tools(fn () => [], true)->definitions(true), 'name');
        self::assertContains(McpPaperclipTools::AGENTS, $names);
        self::assertContains(McpPaperclipTools::CREATE, $names);
        self::assertNotContains(McpPaperclipTools::CREATE, array_column($this->tools(fn () => [], true)->definitions(false), 'name'));

        $other = $this->tools(fn () => [], false);
        self::assertSame([], $other->definitions(true));
        $this->expectException(\InvalidArgumentException::class);
        $other->call(McpPaperclipTools::ISSUES, [], true);
    }

    public function testServedByTheMcpServer(): void
    {
        $server = new McpServerService(false, null, null, null, [$this->tools(fn () => ['status' => 200, 'body' => []])]);
        $names = array_column($server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'], 'name');
        self::assertContains(McpPaperclipTools::ISSUES, $names);

        $result = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => McpPaperclipTools::RUNS, 'arguments' => []]])['result'];
        self::assertFalse($result['isError']);
    }

    public function testDisabledWithoutConfiguration(): void
    {
        unset($_SERVER['PAPERCLIP_API_KEY']);
        putenv('PAPERCLIP_API_KEY');
        self::assertFalse(McpPaperclipTools::enabled());
        self::assertSame([], $this->tools(fn () => [])->definitions(true));
    }

    private function tools(callable $http, bool $superAdmin = true): McpPaperclipTools
    {
        $people = $this->createStub(People::class);
        $people->method('getName')->willReturn('Luiz');
        $roles = $this->createStub(PeopleRoleService::class);
        $roles->method('getCurrentPeople')->willReturn($people);
        $roles->method('isSuperAdmin')->willReturn($superAdmin);

        return new McpPaperclipTools($roles, $http);
    }
}
