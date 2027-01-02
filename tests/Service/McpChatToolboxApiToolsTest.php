<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

// Loaded here: the app's test suite does not use this package's autoload-dev (api-platform-mcp#202).
require_once __DIR__ . '/ConversationMcp.php';

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Service\McpApiCatalogInterface;
use ControleOnline\Service\McpApiTools;
use ControleOnline\Service\McpChatToolbox;
use ControleOnline\Service\McpServerService;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** The AI chat gets the api_* reads, never the api_* mutations (Security review of api-community#549). */
final class McpChatToolboxApiToolsTest extends TestCase
{
    /** @var list<array{0: string, 1: string}> */
    private array $calls = [];

    public function testChatListsOnlyReadOnlyApiTools(): void
    {
        $names = array_column($this->toolbox()->definitions(McpChatToolbox::CHANNEL_WEB, $this->task()), 'name');

        self::assertContains('api_list', $names);
        self::assertContains('api_people_get', $names);
        foreach (['api_people_create', 'api_people_update', 'api_people_delete'] as $mutation) {
            self::assertNotContains($mutation, $names);
        }
    }

    public function testChatRefusesApiMutationsButRunsReads(): void
    {
        $execute = $this->toolbox()->executor(McpChatToolbox::CHANNEL_WEB, $this->task(), $this->createStub(People::class));

        foreach (['api_people_create' => ['body' => []], 'api_people_update' => ['id' => '1'], 'api_people_delete' => ['id' => '1']] as $name => $args) {
            try {
                $execute($name, $args);
                self::fail("chat ran {$name}");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('not available in chat', $e->getMessage());
            }
        }
        self::assertSame([], $this->calls);

        $execute('api_people_get', ['id' => '1']);
        self::assertSame([['GET', '/people/1']], $this->calls);
    }

    private function toolbox(): McpChatToolbox
    {
        $catalog = new class implements McpApiCatalogInterface {
            public function operations(): array
            {
                $op = static fn (string $method, string $path, bool $collection = false, ?array $body = null): array => [
                    'resource' => 'People', 'method' => $method, 'path' => $path, 'collection' => $collection,
                    'kind' => 'rest', 'description' => '', 'query' => [], 'body' => $body,
                ];

                return [
                    $op('GET', '/people/{id}'),
                    $op('POST', '/people', body: ['type' => 'object']),
                    $op('PATCH', '/people/{id}', body: ['type' => 'object']),
                    $op('DELETE', '/people/{id}'),
                ];
            }
        };
        // Writes fully enabled on the MCP side: the chat must still keep the mutations away from the LLM.
        $api = new McpApiTools($catalog, null, function (string $method, string $path): array {
            $this->calls[] = [$method, $path];

            return ['status' => 200, 'body' => []];
        }, true);
        $inner = new McpServerService(false, toolProviders: [$api]);
        $em = $this->createStub(EntityManagerInterface::class);

        return ConversationMcp::toolbox($inner, fn ($mcp, $scope) => new McpChatToolbox($em, $mcp, $this->createStub(StatusService::class), scope: $scope));
    }

    private function task(): Task
    {
        $task = $this->createStub(Task::class);
        $task->method('getType')->willReturn('ia');

        return $task;
    }
}
