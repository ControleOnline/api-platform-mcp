<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\Integration;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Service\McpChatLlmClient;
use ControleOnline\Service\McpChatPrompts;
use ControleOnline\Service\McpChatProviderConfig;
use ControleOnline\Service\McpChatProviderUnavailableException;
use ControleOnline\Service\McpChatRetryLaterException;
use ControleOnline\Service\McpChatService;
use ControleOnline\Service\McpChatTickets;
use ControleOnline\Service\McpChatToolbox;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Every AI of the company answers 503: the customer is told right away, the queue retries later and,
 * when the retries run out, the customer is told a person will answer (api-platform-mcp#189).
 */
final class McpChatProviderUnavailableTest extends TestCase
{
    /** @var list<object> */
    private array $persisted = [];
    private TaskInteration $message;

    public function testFirstFailureHoldsTheCustomerAndAsksTheQueueToRetry(): void
    {
        $service = $this->service();
        try {
            $service->integrate($this->integration(0));
            self::fail('expected a retry');
        } catch (McpChatRetryLaterException) {
        }

        self::assertSame('pending', $this->message->getStatus());
        $public = $this->publicBodies();
        self::assertSame([McpChatService::HOLD_MESSAGE], $public);
    }

    public function testRetriesDoNotRepeatTheHoldMessage(): void
    {
        $service = $this->service();
        $this->expectException(McpChatRetryLaterException::class);
        try {
            $service->integrate($this->integration(2));
        } finally {
            self::assertSame([], $this->publicBodies());
        }
    }

    public function testLastRetryTellsTheCustomerAndLeavesTheNote(): void
    {
        $service = $this->service();
        $service->integrate($this->integration(McpChatService::PROVIDER_RETRIES));

        self::assertSame('error', $this->message->getStatus());
        self::assertSame([McpChatService::GAVE_UP_MESSAGE], $this->publicBodies());
        $private = array_values(array_filter($this->notes(), static fn (TaskInteration $n): bool => $n->getVisibility() === 'private'));
        self::assertCount(1, $private);
        self::assertStringContainsString('HTTP 503', (string) $private[0]->getBody());
    }

    private function integration(int $retry): Integration
    {
        $integration = $this->createStub(Integration::class);
        $integration->method('getBody')->willReturn((string) json_encode(['task_id' => 75, 'interaction_id' => 900, 'company_id' => 1]));
        $integration->method('getRetry')->willReturn($retry);
        $integration->method('getUser')->willReturn(null);

        return $integration;
    }

    private function service(): McpChatService
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn(1);
        $task = new Task();
        $task->setType('relationship');
        $task->setProvider($company);
        $task->setAiAgent('auto');
        $task->setAnnounce(['via:whatsapp']);
        $this->message = new TaskInteration();
        $this->message->setStatus('pending');
        $message = $this->message;

        $this->persisted = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(function (string $class) use ($company, $task, $message) {
            $repository = $this->createStub(EntityRepository::class);
            $repository->method('find')->willReturn(match ($class) {
                People::class => $company,
                Task::class => $task,
                TaskInteration::class => $message,
                default => null,
            });
            $repository->method('findBy')->willReturn([]);

            return $repository;
        });
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([]);
        $em->method('getConnection')->willReturn($connection);
        $em->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });

        $providers = $this->createStub(McpChatProviderConfig::class);
        $providers->method('candidates')->willReturn([['gemini', []], ['claude', []]]);
        $llm = $this->createStub(McpChatLlmClient::class);
        $llm->method('run')->willThrowException(new McpChatProviderUnavailableException('AI provider busy HTTP 503: high demand'));
        $toolbox = $this->createStub(McpChatToolbox::class);
        $toolbox->method('definitions')->willReturn([]);
        $toolbox->method('executor')->willReturn(static fn (string $name, array $args): string => '');

        return new McpChatService(
            $em,
            $this->createStub(Security::class),
            $providers,
            $llm,
            $toolbox,
            new McpChatPrompts(),
            $this->createStub(McpChatTickets::class),
        );
    }

    /** @return list<TaskInteration> */
    private function notes(): array
    {
        return array_values(array_filter($this->persisted, fn (object $e): bool => $e instanceof TaskInteration && $e !== $this->message));
    }

    /** @return list<string> */
    private function publicBodies(): array
    {
        return array_values(array_map(
            static fn (TaskInteration $n): string => (string) $n->getBody(),
            array_filter($this->notes(), static fn (TaskInteration $n): bool => $n->getVisibility() === 'public'),
        ));
    }
}
