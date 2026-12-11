<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

// Loaded here: the app's test suite does not use this package's autoload-dev (api-platform-mcp#202).
require_once __DIR__ . '/ConversationMcp.php';

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\User;
use ControleOnline\Service\McpChatAdminTools;
use ControleOnline\Service\McpChatContact;
use ControleOnline\Service\McpChatToolbox;
use ControleOnline\Service\McpServerService;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

/** Super admin tools of the customer channel (app-community#1779 / #1780). */
final class McpChatAdminToolsTest extends TestCase
{
    public function testNothingIsCreatedWithoutConfirmation(): void
    {
        $client = $this->people(50, 'Cliente X');
        $ticket = $this->tools(null, $client)->execute(McpChatAdminTools::CREATE_TICKET, ['client_id' => 50, 'type' => 'support', 'title' => 'T', 'summary' => 'S', 'confirm' => false], $this->task(), $this->people(1, 'Controle'), $this->people(7, 'Luiz'));
        self::assertStringStartsWith('NOT CREATED', $ticket);
        self::assertStringContainsString('Cliente X', $ticket);
    }

    public function testAnExplicitOrderCountsAsConfirmation(): void
    {
        $definitions = array_column($this->tools(null)->toolDefinitions(), null, 'name');

        self::assertStringContainsString('that request IS the confirmation', $definitions[McpChatAdminTools::CREATE_TICKET]['description']);
    }

    public function testPhonesAreNormalizedToWhatsAppNumbers(): void
    {
        self::assertSame('5511912345678', McpChatAdminTools::normalizePhone('(11) 91234-5678'));
        self::assertSame('5514912345678', McpChatAdminTools::normalizePhone('+55 14 91234-5678'));
        self::assertNull(McpChatAdminTools::normalizePhone('1234'));
    }

    public function testTicketLink(): void
    {
        self::assertSame('https://ia.controleonline.com/ticket/70', McpChatAdminTools::ticketUrl(70));
    }

    public function testConfirmationNamesTheContactWithoutWhatsApp(): void
    {
        $client = $this->people(3, 'Gyros');
        $contact = $this->people(10, 'Leandro');
        $contact->method('getPhone')->willReturn(new \Doctrine\Common\Collections\ArrayCollection());
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id) => $id === 3 ? $client : $contact);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $tools = new McpChatAdminTools($em, $this->createStub(StatusService::class));

        $result = $tools->execute(McpChatAdminTools::CREATE_TICKET, ['client_id' => 3, 'contact_id' => 10, 'type' => 'support', 'title' => 'T', 'summary' => 'S', 'confirm' => false], $this->task(), $this->people(1, 'Controle'), $this->people(7, 'Luiz'));
        self::assertStringContainsString('contact Leandro (NO WhatsApp', $result);

        $result = $tools->execute(McpChatAdminTools::CREATE_TICKET, ['client_id' => 3, 'contact_id' => 10, 'contact_phone' => '(14) 99999-0000', 'type' => 'support', 'title' => 'T', 'summary' => 'S', 'confirm' => false], $this->task(), $this->people(1, 'Controle'), $this->people(7, 'Luiz'));
        self::assertStringContainsString('contact Leandro (WhatsApp 5514999990000)', $result);
    }

    public function testSuperAdminIsNeverHandedOffToHumans(): void
    {
        $names = fn (?People $admin) => array_column($this->toolbox($admin)->definitions(McpChatToolbox::CHANNEL_CUSTOMER, $this->task()), 'name');
        self::assertNotContains('handoff_to_human', $names($this->people(7, 'Luiz')));
        self::assertContains('handoff_to_human', $names(null));

        $execute = $this->toolbox($this->people(7, 'Luiz'))->executor(McpChatToolbox::CHANNEL_CUSTOMER, $this->task(), $this->people(1, 'Controle'));
        self::assertStringStartsWith('NOT DONE', $execute('handoff_to_human', ['type' => 'support', 'summary' => 'x']));
    }

    public function testAdminToolsOnlyForTheSuperAdmin(): void
    {
        $names = fn (?People $admin) => array_column($this->toolbox($admin)->definitions(McpChatToolbox::CHANNEL_CUSTOMER, $this->task()), 'name');

        self::assertContains(McpChatAdminTools::CREATE_TICKET, $names($this->people(7, 'Luiz')));
        self::assertNotContains(McpChatAdminTools::CREATE_TICKET, $names(null));
        self::assertNotContains(McpChatAdminTools::FIND_CLIENT, $names(null));
    }

    public function testTheAiReachesAdminToolsOnlyThroughTheMcp(): void
    {
        $definitions = array_column($this->toolbox($this->people(7, 'Luiz'))->definitions(McpChatToolbox::CHANNEL_CUSTOMER, $this->task()), null, 'name');
        self::assertArrayHasKey('github_issues', $definitions);
        self::assertArrayNotHasKey('write_business_data', $definitions);
        // The conversation is filled by the AI's MCP client, never by the model.
        self::assertArrayNotHasKey('conversation_id', $definitions[McpChatAdminTools::CREATE_TICKET]['schema']['properties']);

        $execute = $this->toolbox($this->people(7, 'Luiz'), $calls)->executor(McpChatToolbox::CHANNEL_CUSTOMER, $this->task(), $this->people(1, 'Controle'));
        self::assertSame('OK', $execute('github_issues', []));
        self::assertSame('OK', $execute(McpChatAdminTools::CREATE_TICKET, ['title' => 'T', 'conversation_id' => 999]));
        self::assertSame('github_issues', $calls[0]['name']);
        self::assertSame(64, $calls[1]['arguments']['conversation_id']);
    }

    public function testOldDirectAccessIsGone(): void
    {
        // app-community#1878: no GitHub/Paperclip tool lives in the chat anymore.
        self::assertSame([McpChatAdminTools::FIND_CLIENT, McpChatAdminTools::CREATE_TICKET], McpChatAdminTools::NAMES);
        self::assertFileDoesNotExist(dirname(__DIR__, 2) . '/src/Service/McpChatPaperclipTools.php');
        self::assertFalse(method_exists(McpChatAdminTools::class, 'githubRequest'));

        $execute = $this->toolbox($this->people(7, 'Luiz'))->executor(McpChatToolbox::CHANNEL_CUSTOMER, $this->task(), $this->people(1, 'Controle'));
        $this->expectException(\InvalidArgumentException::class);
        $execute('create_github_issue', ['title' => 'x', 'body' => 'y', 'confirm' => true]);
    }

    public function testAdminToolIsRefusedForEveryoneElse(): void
    {
        $execute = $this->toolbox(null)->executor(McpChatToolbox::CHANNEL_CUSTOMER, $this->task(), $this->people(1, 'Controle'));

        $this->expectException(\InvalidArgumentException::class);
        $execute(McpChatAdminTools::FIND_CLIENT, ['query' => 'Gyros']);
    }

    private function tools(?callable $http, ?People $found = null): McpChatAdminTools
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturn($found);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        return new McpChatAdminTools($em, $this->createStub(StatusService::class));
    }

    private function toolbox(?People $admin, ?array &$calls = null): McpChatToolbox
    {
        $calls = [];
        $server = $this->createStub(McpServerService::class);
        // The MCP server lists the admin tools only to the super admin (it checks his role itself).
        $server->method('handle')->willReturnCallback(function (array $payload) use ($admin, &$calls) {
            if ($payload['method'] === 'tools/list') {
                return ['result' => ['tools' => $admin ? [
                    ['name' => McpChatAdminTools::FIND_CLIENT, 'inputSchema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]]],
                    ['name' => McpChatAdminTools::CREATE_TICKET, 'inputSchema' => ['type' => 'object', 'properties' => ['conversation_id' => ['type' => 'integer'], 'title' => ['type' => 'string']]]],
                    ['name' => 'github_issues', 'inputSchema' => ['type' => 'object']],
                    ['name' => 'write_business_data', 'inputSchema' => ['type' => 'object']],
                ] : []]];
            }
            $calls[] = $payload['params'];

            return ['result' => ['content' => [['type' => 'text', 'text' => 'OK']]]];
        });
        $contact = $this->createStub(McpChatContact::class);
        $contact->method('dataUser')->willReturn($admin ? $this->createStub(User::class) : null);
        $contact->method('superAdmin')->willReturn($admin);

        return ConversationMcp::toolbox($server, fn ($mcp, $scope) => new McpChatToolbox($this->createStub(EntityManagerInterface::class), $mcp, $this->createStub(StatusService::class), null, null, $contact, scope: $scope));
    }

    private function task(): Task
    {
        $task = $this->createStub(Task::class);
        $task->method('getId')->willReturn(64);
        $task->method('getType')->willReturn('support');

        return $task;
    }

    private function people(int $id, string $name): People
    {
        $people = $this->createStub(People::class);
        $people->method('getId')->willReturn($id);
        $people->method('getName')->willReturn($name);

        return $people;
    }
}
