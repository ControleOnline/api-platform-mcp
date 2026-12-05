<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Service\McpChatLlmClient;
use ControleOnline\Service\McpChatPrompts;
use ControleOnline\Service\McpChatProviderConfig;
use ControleOnline\Service\McpChatService;
use ControleOnline\Service\McpChatTickets;
use ControleOnline\Service\McpChatToolbox;
use ControleOnline\Service\TicketAttendanceService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * A failure while preparing the AI run (e.g. creating the AI person) is no longer silent: the team gets the
 * internal note and the customer's message is marked as an error instead of staying pending (app-community#1829).
 */
final class McpChatRunFailureTest extends TestCase
{
    public function testAFailureBeforeTheLlmLeavesTheNoteAndMarksTheMessage(): void
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn(1);
        $task = new Task();
        $task->setType('support');
        $task->setProvider($company);
        $task->setAiAgent('auto');
        $task->setAnnounce(['via:app']);
        $message = new TaskInteration();
        $message->setStatus('pending');

        $persisted = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(function (string $class) use ($company, $task, $message) {
            $repository = $this->createStub(EntityRepository::class);
            $repository->method('find')->willReturn(match ($class) {
                People::class => $company,
                Task::class => $task,
                TaskInteration::class => $message,
                default => null,
            });

            return $repository;
        });
        $em->method('getConnection')->willReturn($this->createStub(Connection::class));
        $em->method('persist')->willReturnCallback(function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });

        $attendance = $this->createStub(TicketAttendanceService::class);
        $attendance->method('aiPeople')->willThrowException(new \RuntimeException('You are not allowed to manage this people link.'));
        $llm = $this->createMock(McpChatLlmClient::class);
        $llm->expects(self::never())->method('run');

        $service = new McpChatService(
            $em,
            $this->createStub(Security::class),
            $this->createStub(McpChatProviderConfig::class),
            $llm,
            $this->createStub(McpChatToolbox::class),
            new McpChatPrompts(),
            $this->createStub(McpChatTickets::class),
            attendance: $attendance,
        );
        $service->processQueuedChat(['task_id' => 56, 'interaction_id' => 342, 'company_id' => 1]);

        self::assertSame('error', $message->getStatus());
        $notes = array_values(array_filter($persisted, static fn (object $e): bool => $e instanceof TaskInteration && $e !== $message));
        self::assertCount(1, $notes);
        self::assertSame('private', $notes[0]->getVisibility());
        self::assertStringContainsString('Falha na resposta automática: You are not allowed', (string) $notes[0]->getBody());
    }
}
