<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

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
    public function testOnlyControleOnlineRepositories(): void
    {
        self::assertTrue(McpChatAdminTools::allowedRepository('app-community'));
        self::assertTrue(McpChatAdminTools::allowedRepository('api-platform-mcp'));
        self::assertTrue(McpChatAdminTools::allowedRepository('ui-crm'));
        self::assertFalse(McpChatAdminTools::allowedRepository('../other/repo'));
        self::assertFalse(McpChatAdminTools::allowedRepository('random-repo'));
    }

    public function testNothingIsCreatedWithoutConfirmation(): void
    {
        $calls = 0;
        $tools = $this->tools(function () use (&$calls) {
            $calls++;

            return ['status' => 201, 'body' => ['number' => 1]];
        });
        $result = $tools->execute(McpChatAdminTools::CREATE_ISSUE, ['title' => 'Erro', 'body' => 'Detalhes', 'confirm' => false], $this->task(), $this->people(1, 'Controle'), $this->people(7, 'Luiz'));
        self::assertStringStartsWith('NOT CREATED', $result);

        $client = $this->people(50, 'Cliente X');
        $ticket = $this->tools(null, $client)->execute(McpChatAdminTools::CREATE_TICKET, ['client_id' => 50, 'type' => 'support', 'title' => 'T', 'summary' => 'S', 'confirm' => false], $this->task(), $this->people(1, 'Controle'), $this->people(7, 'Luiz'));
        self::assertStringStartsWith('NOT CREATED', $ticket);
        self::assertStringContainsString('Cliente X', $ticket);
        self::assertSame(0, $calls);
    }

    public function testConfirmedIssueIsCreatedInTheChosenRepository(): void
    {
        $request = null;
        $tools = $this->tools(function (string $method, string $path, array $payload) use (&$request) {
            $request = [$method, $path, $payload];

            return ['status' => 201, 'body' => ['number' => 1790, 'html_url' => 'https://github.com/ControleOnline/ui-crm/issues/1790']];
        });

        $result = $tools->execute(McpChatAdminTools::CREATE_ISSUE, ['repository' => 'ui-crm', 'title' => 'Botão some', 'body' => 'Passos', 'confirm' => true], $this->task(), $this->people(1, 'Controle'), $this->people(7, 'Luiz'));

        self::assertSame('OK: issue #1790 created: https://github.com/ControleOnline/ui-crm/issues/1790', $result);
        self::assertSame(['POST', '/repos/ControleOnline/ui-crm/issues'], [$request[0], $request[1]]);
        self::assertStringContainsString('Aberta por Luiz pelo atendimento (IA), conversa #64.', $request[2]['body']);
    }

    public function testAdminToolsOnlyForTheSuperAdmin(): void
    {
        $names = fn (?People $admin) => array_column($this->toolbox($admin)->definitions(McpChatToolbox::CHANNEL_CUSTOMER, $this->task()), 'name');

        self::assertContains(McpChatAdminTools::CREATE_TICKET, $names($this->people(7, 'Luiz')));
        self::assertNotContains(McpChatAdminTools::CREATE_TICKET, $names(null));
        self::assertNotContains(McpChatAdminTools::FIND_CLIENT, $names(null));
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

        return new McpChatAdminTools($em, $this->createStub(StatusService::class), null, $http);
    }

    private function toolbox(?People $admin): McpChatToolbox
    {
        $server = $this->createStub(McpServerService::class);
        $server->method('handle')->willReturn(['result' => ['tools' => []]]);
        $contact = $this->createStub(McpChatContact::class);
        $contact->method('dataUser')->willReturn($admin ? $this->createStub(User::class) : null);
        $contact->method('superAdmin')->willReturn($admin);

        return new McpChatToolbox($this->createStub(EntityManagerInterface::class), $server, $this->createStub(StatusService::class), null, null, $contact, $this->tools(null));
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
