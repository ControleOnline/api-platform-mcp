<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Service\McpChatPaperclipTools;
use PHPUnit\Framework\TestCase;

/** Bridge to Paperclip for the super admin (app-community#1781). */
final class McpChatPaperclipToolsTest extends TestCase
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
        $tools = new McpChatPaperclipTools(function (string $method, string $path, ?array $payload) use (&$calls) {
            $calls[] = [$method, $path];

            return ['status' => 200, 'body' => [['identifier' => 'CON-785', 'title' => 'Header', 'status' => 'todo', 'updatedAt' => '2026-11-20']]];
        });

        $result = json_decode($tools->execute(McpChatPaperclipTools::ISSUES, ['query' => 'app-community#1785'], $this->task(), $this->admin()), true);

        self::assertSame('CON-785', $result['issues'][0]['issue']);
        self::assertSame('https://ia.example.test/issues/CON-785', $result['issues'][0]['link']);
        self::assertSame('GET', $calls[0][0]);
        self::assertStringStartsWith('/api/companies/c1/issues?', $calls[0][1]);
        self::assertStringContainsString('q=app-community%231785', $calls[0][1]);
        self::assertStringContainsString('status=todo%2Cin_progress%2Cin_review%2Cblocked', $calls[0][1]);
    }

    public function testWritesOnlyAfterConfirmation(): void
    {
        $calls = [];
        $tools = new McpChatPaperclipTools(function (string $method, string $path, ?array $payload) use (&$calls) {
            $calls[] = [$method, $path, $payload];

            return ['status' => 201, 'body' => ['identifier' => 'CON-900']];
        });

        $draft = $tools->execute(McpChatPaperclipTools::UPDATE, ['issue' => 'con-785', 'status' => 'todo', 'confirm' => false], $this->task(), $this->admin());
        self::assertStringStartsWith('NOT CHANGED', $draft);
        self::assertSame([], $calls);

        $tools->execute(McpChatPaperclipTools::UPDATE, ['issue' => 'con-785', 'status' => 'todo', 'confirm' => true], $this->task(), $this->admin());
        self::assertSame(['PATCH', '/api/issues/CON-785'], [$calls[0][0], $calls[0][1]]);
        self::assertSame('todo', $calls[0][2]['status']);
        self::assertStringContainsString('Luiz pelo WhatsApp', $calls[0][2]['comment']);

        $created = $tools->execute(McpChatPaperclipTools::CREATE, ['title' => 'T', 'description' => 'D', 'confirm' => true], $this->task(), $this->admin());
        self::assertSame('OK: Paperclip issue CON-900 created: https://ia.example.test/issues/CON-900', $created);
    }

    public function testRejectsBadReferencesAndHttpErrors(): void
    {
        $tools = new McpChatPaperclipTools(fn () => ['status' => 403, 'body' => ['error' => 'Forbidden']]);

        try {
            $tools->execute(McpChatPaperclipTools::ISSUE, ['issue' => '../../x'], $this->task(), $this->admin());
            self::fail('bad reference accepted');
        } catch (\InvalidArgumentException) {
        }
        $this->expectExceptionMessage('Paperclip answered HTTP 403: Forbidden.');
        $tools->execute(McpChatPaperclipTools::RUNS, [], $this->task(), $this->admin());
    }

    public function testDisabledWithoutConfiguration(): void
    {
        unset($_SERVER['PAPERCLIP_API_KEY']);
        putenv('PAPERCLIP_API_KEY');
        self::assertFalse(McpChatPaperclipTools::enabled());
    }

    private function task(): Task
    {
        $task = $this->createStub(Task::class);
        $task->method('getId')->willReturn(64);

        return $task;
    }

    private function admin(): People
    {
        $people = $this->createStub(People::class);
        $people->method('getName')->willReturn('Luiz');

        return $people;
    }
}
