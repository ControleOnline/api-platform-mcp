<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Service\McpChatPrompts;
use ControleOnline\Service\McpChatToolbox;
use PHPUnit\Framework\TestCase;

final class McpChatPromptsTest extends TestCase
{
    private function people(int $id, string $name = ''): People
    {
        $p = $this->createStub(People::class);
        $p->method('getId')->willReturn($id);
        $p->method('getName')->willReturn($name);

        return $p;
    }

    private function row(People $by, string $body, string $visibility): TaskInteration
    {
        $r = $this->createStub(TaskInteration::class);
        $r->method('getRegisteredBy')->willReturn($by);
        $r->method('getBody')->willReturn($body);
        $r->method('getVisibility')->willReturn($visibility);

        return $r;
    }

    public function testCustomerHistoryLabelsEmployeesAndEndsWithUser(): void
    {
        $company = $this->people(1);
        $client = $this->people(2, 'Maria');
        $seller = $this->people(3, 'Ana');
        $task = $this->createStub(Task::class);
        $task->method('getClient')->willReturn($client);

        $history = (new McpChatPrompts())->history([
            $this->row($company, 'Olá! Posso ajudar?', 'public'),      // dropped: must start with user
            $this->row($client, 'Quero um orçamento', 'public'),
            $this->row($company, 'Claro, para quantas lojas?', 'public'),
            $this->row($seller, 'Ofereça o plano anual', 'private'),
            $this->row($seller, 'Oi Maria, sou a Ana', 'public'),
            $this->row($company, 'resumo', 'private'),
        ], $company, $task, McpChatToolbox::CHANNEL_CUSTOMER);

        self::assertSame(['user', 'assistant', 'user', 'user', 'assistant', 'user'], array_column($history, 'role'));
        self::assertSame('Quero um orçamento', $history[0]['content']);
        self::assertSame('[Interno — Ana] Ofereça o plano anual', $history[2]['content']);
        self::assertSame('[Interno — Ana respondeu ao cliente] Oi Maria, sou a Ana', $history[3]['content']);
        self::assertSame('[Interno — nota] resumo', $history[4]['content']);
        self::assertSame('[Interno] Continue o atendimento.', $history[5]['content']);
    }

    /** Lave-Go ticket 1: the client (also an employee) put the AI on; his private note is not his question. */
    public function testPrivateNoteByTheClientIsNeverTheCustomerSpeaking(): void
    {
        $company = $this->people(3);
        $client = $this->people(14, 'Cliente');
        $task = $this->createStub(Task::class);
        $task->method('getClient')->willReturn($client);
        $rows = [
            $this->row($client, 'Quais as minhas empresas?', 'public'),
            $this->row($client, '[Instruções para a IA] Fazer o primeiro contato.', 'private'),
        ];

        $history = (new McpChatPrompts())->history($rows, $company, $task, McpChatToolbox::CHANNEL_CUSTOMER);

        self::assertSame('Quais as minhas empresas?', $history[0]['content']);
        self::assertSame('[Interno — nota] [Instruções para a IA] Fazer o primeiro contato.', $history[1]['content']);
        self::assertSame('customer', McpChatPrompts::effectiveTrigger('assign', $rows, $task));
        self::assertSame('assign', McpChatPrompts::effectiveTrigger('assign', [$rows[1]], $task));
        self::assertSame('customer', McpChatPrompts::effectiveTrigger('customer', [], $task));
    }

    /** The company's own number writing in: the client is the company and its question still reaches the AI (#1827). */
    public function testTheCompanyAsClientSpeaksAsTheUser(): void
    {
        $company = $this->people(1, 'CONTROLE ONLINE');
        $ai = $this->people(9, 'Assistente');
        $task = $this->createStub(Task::class);
        $task->method('getClient')->willReturn($company);

        $history = (new McpChatPrompts())->history([
            $this->row($company, 'Como editar o contato de um cliente no CRM?', 'public'),
        ], $company, $task, McpChatToolbox::CHANNEL_CUSTOMER, [9]);

        self::assertSame([['role' => 'user', 'content' => 'Como editar o contato de um cliente no CRM?']], $history);

        $history = (new McpChatPrompts())->history([
            $this->row($company, 'Oi', 'public'),
            $this->row($ai, 'Olá! Como posso ajudar?', 'public'),
            $this->row($company, 'Quero um relatório', 'public'),
        ], $company, $task, McpChatToolbox::CHANNEL_CUSTOMER, [9]);

        self::assertSame(['user', 'assistant', 'user'], array_column($history, 'role'));
    }

    public function testAiPeopleSpeakAsTheAssistant(): void
    {
        $company = $this->people(1);
        $client = $this->people(2, 'Luiz');
        $ai = $this->people(106477, 'Assistente de Suporte IA');
        $task = $this->createStub(Task::class);
        $task->method('getClient')->willReturn($client);

        $history = (new McpChatPrompts())->history([
            $this->row($client, 'Quanto vendi?', 'public'),
            $this->row($ai, 'Vou consultar.', 'public'),
            $this->row($client, 'E então?', 'public'),
        ], $company, $task, McpChatToolbox::CHANNEL_CUSTOMER, [106477]);

        self::assertSame(['user', 'assistant', 'user'], array_column($history, 'role'));
        self::assertSame('Vou consultar.', $history[1]['content']);
    }

    public function testCleanAnswerDropsCopiedHistoryLabels(): void
    {
        self::assertSame('Olá Luiz', McpChatPrompts::cleanAnswer('[Interno — Assistente de Suporte IA respondeu ao cliente] Olá Luiz'));
        self::assertSame('Olá', McpChatPrompts::cleanAnswer("  [Interno] [Interno — nota]
Olá"));
        self::assertSame('Sem [Interno] no começo', McpChatPrompts::cleanAnswer('Sem [Interno] no começo'));
    }

    public function testInternalChatKeepsPlainRoles(): void
    {
        $company = $this->people(1);
        $employee = $this->people(5, 'Luiz');
        $task = $this->createStub(Task::class);
        $task->method('getClient')->willReturn($employee);

        $history = (new McpChatPrompts())->history([
            $this->row($employee, 'quantos pedidos hoje?', 'private'),
        ], $company, $task, McpChatToolbox::CHANNEL_WEB);

        self::assertSame([['role' => 'user', 'content' => 'quantos pedidos hoje?']], $history);
    }

    public function testEmptyHistoryStartsTheConversation(): void
    {
        $task = $this->createStub(Task::class);
        $history = (new McpChatPrompts())->history([], $this->people(1), $task, McpChatToolbox::CHANNEL_CUSTOMER);

        self::assertSame('[Interno] Inicie o atendimento.', $history[0]['content']);
    }

    /** #171: a company is never used as the customer's name; fixed rules ask for a real answer in pt-BR. */
    public function testCustomerPromptNeverGreetsTheCompanyAndKeepsTheFixedRules(): void
    {
        $company = $this->people(1, 'Controle Online');
        $client = $this->createStub(People::class);
        $client->method('getId')->willReturn(2);
        $client->method('getName')->willReturn('Controle Online');
        $client->method('getPeopleType')->willReturn('J');
        $task = $this->createStub(Task::class);
        $task->method('getClient')->willReturn($client);
        $task->method('getType')->willReturn('support');
        $task->method('getName')->willReturn('Dúvida');

        $prompt = (new McpChatPrompts())->system(McpChatToolbox::CHANNEL_CUSTOMER, 'customer', $company, $task, '');

        self::assertStringContainsString('cliente (nome ainda não informado)', $prompt);
        self::assertStringContainsString(McpChatPrompts::CUSTOMER_RULES, $prompt);
        self::assertStringContainsString('nunca responda só', $prompt);
        self::assertStringContainsString('português do Brasil', $prompt);
    }

    public function testCustomerIsGreetedByTheFirstName(): void
    {
        $client = $this->createStub(People::class);
        $client->method('getName')->willReturn('Maria  Souza');
        $client->method('getPeopleType')->willReturn('F');
        $task = $this->createStub(Task::class);
        $task->method('getClient')->willReturn($client);
        $task->method('getType')->willReturn('support');

        $prompt = (new McpChatPrompts())->system(McpChatToolbox::CHANNEL_CUSTOMER, 'customer', $this->people(1, 'X'), $task, '');

        self::assertStringContainsString('cliente Maria.', $prompt);
        self::assertSame('', McpChatPrompts::firstName('  '));
    }
}
