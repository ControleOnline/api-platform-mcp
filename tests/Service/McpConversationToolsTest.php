<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Service\McpChatToolbox;
use ControleOnline\Service\McpConversationScope;
use ControleOnline\Service\McpConversationTools;
use ControleOnline\Service\McpServerService;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** api-platform-mcp#195: the conversation tools are MCP tools, only for the AI answering that conversation. */
final class McpConversationToolsTest extends TestCase
{
    public function testExternalClientNeitherSeesNorCallsThem(): void
    {
        [$server] = $this->server();
        $names = array_column($server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'], 'name');
        self::assertNotContains('classify_task', $names);
        self::assertNotContains('handoff_to_human', $names);

        $call = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'classify_task', 'arguments' => ['title' => 'x']]]);
        self::assertArrayHasKey('error', $call);
    }

    public function testOpenConversationListsThemAndChecksTheConversation(): void
    {
        [$server, $scope] = $this->server();
        $task = $this->task(75);
        $company = $this->createStub(People::class);

        $names = $scope->within(McpChatToolbox::CHANNEL_CUSTOMER, $task, $company, fn () => array_column(
            $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'],
            'name',
        ));
        self::assertContains('classify_task', $names);
        self::assertContains('handoff_to_human', $names);

        $other = $scope->within(McpChatToolbox::CHANNEL_CUSTOMER, $task, $company, fn () => $server->handle([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => 'classify_task', 'arguments' => ['conversation_id' => 76, 'title' => 'x']],
        ])['result']);
        self::assertTrue($other['isError']);
        self::assertStringContainsString('not the conversation being answered', $other['content'][0]['text']);
    }

    /** @return array{McpServerService, McpConversationScope} */
    private function server(): array
    {
        $providers = new \ArrayObject();
        $server = new McpServerService(false, null, null, null, $providers);
        $scope = new McpConversationScope();
        $toolbox = new McpChatToolbox($this->createStub(EntityManagerInterface::class), $server, $this->createStub(StatusService::class), scope: $scope);
        $providers->append(new McpConversationTools($scope, $toolbox));

        return [$server, $scope];
    }

    private function task(int $id): Task
    {
        $task = $this->createStub(Task::class);
        $task->method('getId')->willReturn($id);
        $task->method('getType')->willReturn('ia');

        return $task;
    }
}
