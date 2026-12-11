<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

// Loaded here: the app's test suite does not use this package's autoload-dev (api-platform-mcp#202).
require_once __DIR__ . '/ConversationMcp.php';

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\User;
use ControleOnline\Service\McpChatContact;
use ControleOnline\Service\McpChatToolbox;
use ControleOnline\Service\McpServerService;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** Customer channel (app-community#1768): business data only for an identified contact, read-only tools only. */
final class McpChatToolboxCustomerTest extends TestCase
{
    public function testUnknownContactGetsPreRegistrationButNoData(): void
    {
        $names = array_column($this->toolbox(null)->definitions(McpChatToolbox::CHANNEL_CUSTOMER, $this->task()), 'name');

        self::assertSame(['handoff_to_human', 'classify_task', 'resolve_ticket', 'register_contact'], $names);
    }

    public function testIdentifiedContactGetsOnlyReadOnlyMcpTools(): void
    {
        $names = array_column(
            $this->toolbox($this->createStub(User::class))->definitions(McpChatToolbox::CHANNEL_CUSTOMER, $this->task()),
            'name',
        );

        self::assertSame(
            ['handoff_to_human', 'classify_task', 'resolve_ticket', 'register_contact', 'list_my_companies', 'list_query_datasets', 'query_business_data'],
            $names,
        );
    }

    public function testDataToolIsRefusedWithoutAnIdentifiedContact(): void
    {
        $execute = $this->toolbox(null)->executor(McpChatToolbox::CHANNEL_CUSTOMER, $this->task(), $this->createStub(People::class));

        $this->expectException(\InvalidArgumentException::class);
        $execute('query_business_data', ['dataset' => 'invoices']);
    }

    public function testWriteToolIsNeverAvailableToTheCustomer(): void
    {
        $execute = $this->toolbox($this->createStub(User::class))
            ->executor(McpChatToolbox::CHANNEL_CUSTOMER, $this->task(), $this->createStub(People::class));

        $this->expectException(\InvalidArgumentException::class);
        $execute('write_business_data', []);
    }

    private function toolbox(?User $dataUser): McpChatToolbox
    {
        $server = $this->createStub(McpServerService::class);
        $server->method('handle')->willReturn(['result' => ['tools' => array_map(
            static fn (string $name): array => ['name' => $name, 'description' => $name, 'inputSchema' => ['type' => 'object']],
            ['list_my_companies', 'health_check', 'list_query_datasets', 'query_business_data', 'write_business_data', 'mercadolivre_import_orders'],
        )]]);
        $contact = $this->createStub(McpChatContact::class);
        $contact->method('dataUser')->willReturn($dataUser);
        $em = $this->createStub(EntityManagerInterface::class);

        return ConversationMcp::toolbox($server, fn ($mcp, $scope) => new McpChatToolbox($em, $mcp, $this->createStub(StatusService::class), null, null, $contact, scope: $scope));
    }

    private function task(): Task
    {
        $task = $this->createStub(Task::class);
        $task->method('getType')->willReturn('ia');

        return $task;
    }
}
