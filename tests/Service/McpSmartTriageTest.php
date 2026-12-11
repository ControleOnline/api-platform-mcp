<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

// Loaded here: the app's test suite does not use this package's autoload-dev (api-platform-mcp#202).
require_once __DIR__ . '/ConversationMcp.php';

use ControleOnline\Entity\People;
use ControleOnline\Entity\Status;
use ControleOnline\Entity\Task;
use ControleOnline\Service\McpChatLlmClient;
use ControleOnline\Service\McpChatProviderConfig;
use ControleOnline\Service\McpChatToolbox;
use ControleOnline\Service\McpConversationClassifier;
use ControleOnline\Service\McpServerService;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** Smart triage (app-community#1813): the AI picks the department and closes what it solved. */
final class McpSmartTriageTest extends TestCase
{
    public function testTheClassifierOnlyAcceptsAnEnabledDepartment(): void
    {
        $contexts = ['support', 'relationship'];

        self::assertSame('support', McpConversationClassifier::parse(" Support.\n", $contexts));
        self::assertSame('relationship', McpConversationClassifier::parse('"relationship"', $contexts));
        self::assertNull(McpConversationClassifier::parse('unknown', $contexts));
        self::assertNull(McpConversationClassifier::parse('financeiro', $contexts));
        self::assertStringContainsString('- relationship: Comercial', McpConversationClassifier::prompt('quero um orçamento', $contexts));
    }

    public function testTheClassifierAsksTheCompanyAiAndFallsBackToTheMenu(): void
    {
        $company = $this->createStub(People::class);
        $providers = $this->createStub(McpChatProviderConfig::class);
        $providers->method('candidates')->willReturn([['claude', ['api_key' => 'x']]]);
        $llm = $this->createStub(McpChatLlmClient::class);
        $llm->method('run')->willReturn('relationship');

        $classifier = new McpConversationClassifier($providers, $llm);
        self::assertSame('relationship', $classifier->classify($company, 'Quanto custa o plano anual?', ['support', 'relationship']));
        self::assertNull($classifier->classify($company, '   ', ['support', 'relationship']), 'empty message');
        self::assertNull($classifier->classify($company, 'oi', ['support']), 'one department: nothing to pick');

        $failing = $this->createStub(McpChatLlmClient::class);
        $failing->method('run')->willThrowException(new \RuntimeException('provider down'));
        self::assertNull((new McpConversationClassifier($providers, $failing))->classify($company, 'erro no login', ['support', 'relationship']));

        $noAi = $this->createStub(McpChatProviderConfig::class);
        $noAi->method('candidates')->willReturn([]);
        self::assertNull((new McpConversationClassifier($noAi, $llm))->classify($company, 'erro no login', ['support', 'relationship']));
    }

    public function testResolveIsOfferedOnAiAndSupportRequestsOnly(): void
    {
        self::assertContains(McpChatToolbox::RESOLVE_TOOL, $this->toolNames('ia'));
        self::assertContains(McpChatToolbox::RESOLVE_TOOL, $this->toolNames('support'));
        self::assertNotContains(McpChatToolbox::RESOLVE_TOOL, $this->toolNames('relationship'));
    }

    public function testResolveClosesTheRequestAndLeavesANote(): void
    {
        $closed = new Status();
        $statuses = $this->createMock(StatusService::class);
        $statuses->expects(self::once())->method('discoveryStatus')->with('closed', 'closed', 'support')->willReturn($closed);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist');
        $task = $this->createMock(Task::class);
        $task->method('getType')->willReturn('support');
        $task->expects(self::once())->method('setTaskStatus')->with($closed);

        $answer = ConversationMcp::toolbox(null, fn ($mcp, $scope) => new McpChatToolbox($em, $mcp, $statuses, scope: $scope))
            ->executor(McpChatToolbox::CHANNEL_CUSTOMER, $task, $this->createStub(People::class))(McpChatToolbox::RESOLVE_TOOL, ['reason' => 'Enviado o artigo da wiki']);

        self::assertStringStartsWith('OK: request closed', $answer);
    }

    public function testResolveIsRefusedOnACrmDeal(): void
    {
        $task = $this->createStub(Task::class);
        $task->method('getType')->willReturn('relationship');

        $this->expectException(\InvalidArgumentException::class);
        ConversationMcp::toolbox(null, fn ($mcp, $scope) => new McpChatToolbox($this->createStub(EntityManagerInterface::class), $mcp, $this->createStub(StatusService::class), scope: $scope))
            ->executor(McpChatToolbox::CHANNEL_CUSTOMER, $task, $this->createStub(People::class))(McpChatToolbox::RESOLVE_TOOL, ['reason' => 'x']);
    }

    /** @return list<string> */
    private function toolNames(string $type): array
    {
        $task = $this->createStub(Task::class);
        $task->method('getType')->willReturn($type);
        $toolbox = ConversationMcp::toolbox(null, fn ($mcp, $scope) => new McpChatToolbox($this->createStub(EntityManagerInterface::class), $mcp, $this->createStub(StatusService::class), scope: $scope));

        return array_column($toolbox->definitions(McpChatToolbox::CHANNEL_CUSTOMER, $task), 'name');
    }
}
