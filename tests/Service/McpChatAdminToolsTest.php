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
        self::assertTrue(McpChatAdminTools::allowedRepository('lave-go'));
        self::assertTrue(McpChatAdminTools::allowedRepository('app-lave-go'));
        self::assertFalse(McpChatAdminTools::allowedRepository('other/repo'));
        self::assertFalse(McpChatAdminTools::allowedRepository(''));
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

    public function testSameIssueIsNotCreatedTwice(): void
    {
        $posts = 0;
        $tools = $this->tools(function (string $method, string $path) use (&$posts) {
            if ($method === 'GET') {
                self::assertStringStartsWith('/repos/ControleOnline/app-community/issues?', $path);

                return ['status' => 200, 'body' => [
                    ['number' => 1815, 'title' => 'Outra', 'html_url' => 'x', 'created_at' => gmdate('Y-m-d\TH:i:s\Z')],
                    ['number' => 1816, 'title' => 'Análise de conversas', 'html_url' => 'https://github.com/ControleOnline/app-community/issues/1816', 'created_at' => gmdate('Y-m-d\TH:i:s\Z')],
                ]];
            }
            $posts++;

            return ['status' => 201, 'body' => ['number' => 1817]];
        });

        $result = $tools->execute(McpChatAdminTools::CREATE_ISSUE, ['title' => 'análise de conversas ', 'body' => 'B', 'confirm' => true], $this->task(), $this->people(1, 'Controle'), $this->people(7, 'Luiz'));

        self::assertSame('ALREADY EXISTS (not created again): issue #1816: https://github.com/ControleOnline/app-community/issues/1816', $result);
        self::assertSame(0, $posts);
    }

    public function testEscapedLineBreaksBecomeRealOnes(): void
    {
        $body = null;
        $tools = $this->tools(function (string $method, string $path, array $payload) use (&$body) {
            if ($method === 'POST') {
                $body = $payload['body'];
            }

            return $method === 'GET' ? ['status' => 200, 'body' => []] : ['status' => 201, 'body' => ['number' => 1818, 'html_url' => 'u']];
        });

        $tools->execute(McpChatAdminTools::CREATE_ISSUE, ['title' => 'Worker', 'body' => '- Campo na task.\n- Worker semanal.', 'confirm' => true], $this->task(), $this->people(1, 'Controle'), $this->people(7, 'Luiz'));

        self::assertStringStartsWith("- Campo na task.\n- Worker semanal.\n\n---", $body);
    }

    public function testAnExplicitOrderCountsAsConfirmation(): void
    {
        $definitions = array_column($this->tools(null)->definitions(true), null, 'name');

        self::assertStringContainsString('that request IS the confirmation', $definitions[McpChatAdminTools::CREATE_ISSUE]['description']);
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

    public function testCountsOpenIssuesOfTheOrganization(): void
    {
        $_SERVER['GITHUB_ISSUES_TOKEN'] = 't';
        $request = null;
        $tools = $this->tools(function (string $method, string $path, array $payload) use (&$request) {
            $request = [$method, $path];

            return ['status' => 200, 'body' => ['total_count' => 42, 'items' => [['number' => 1789, 'title' => 'X', 'repository_url' => 'https://api.github.com/repos/ControleOnline/app-community', 'html_url' => 'u']]]];
        });
        try {
            $result = json_decode($tools->execute(McpChatAdminTools::LIST_ISSUES, [], $this->task(), $this->people(1, 'Controle'), $this->people(7, 'Luiz')), true);
        } finally {
            unset($_SERVER['GITHUB_ISSUES_TOKEN']);
        }

        self::assertSame(42, $result['total']);
        self::assertSame('app-community', $result['latest'][0]['repository']);
        self::assertSame('GET', $request[0]);
        self::assertStringContainsString('q=is%3Aissue+is%3Aopen+org%3AControleOnline', $request[1]);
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
