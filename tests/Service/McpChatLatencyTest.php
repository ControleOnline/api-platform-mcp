<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Service\McpChatLatency;
use ControleOnline\Service\McpChatLlmClient;
use ControleOnline\Service\McpChatPrompts;
use ControleOnline\Service\McpChatProviderConfig;
use ControleOnline\Service\McpChatService;
use ControleOnline\Service\McpChatTickets;
use ControleOnline\Service\McpChatToolbox;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\SecurityBundle\Security;

/** Every AI answer logs how long each stage took (api-platform-mcp#206, api-community#518). */
final class McpChatLatencyTest extends TestCase
{
    public function testStagesAreMeasuredFromTheCustomersMessage(): void
    {
        $latency = new McpChatLatency(1000.0, 988.0);
        $latency->mark('burst', 1010.0);
        $latency->mark('context', 1010.25);
        $latency->mark('model', 1016.0);
        $latency->mark('send', 1016.5);

        self::assertSame([
            'queue_ms' => 12000,
            'burst_ms' => 10000,
            'context_ms' => 250,
            'model_ms' => 5750,
            'send_ms' => 500,
            'total_ms' => 28500,
        ], $latency->context());
        self::assertFalse($latency->isSlow());
    }

    public function testWithoutTheMessageThereIsNoQueueStage(): void
    {
        $latency = new McpChatLatency(1000.0);
        $latency->mark('model', 1061.0);

        self::assertSame(['model_ms' => 61000, 'total_ms' => 61000], $latency->context());
        self::assertTrue($latency->isSlow());
    }

    public function testAMessageSavedAfterTheJobStartedNeverGivesNegativeTimes(): void
    {
        // created_at has second precision and may come from another clock.
        $latency = new McpChatLatency(1000.0, 1000.9);
        $latency->mark('send', 1001.0);

        self::assertSame(['queue_ms' => 0, 'send_ms' => 1000, 'total_ms' => 1000], $latency->context());
    }

    public function testTheAnswerLogsItsStages(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message, $context];
            }
        };

        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn(1);
        $company->method('getName')->willReturn('Loja');
        $task = new Task();
        $task->setType('ia-customer');
        $task->setProvider($company);
        $task->setAiAgent('auto');
        $task->setAnnounce(['via:app']);
        $message = new TaskInteration();
        $message->setStatus('pending');
        $message->setCreatesAt(new \DateTime('-5 seconds'));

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
        $em->method('getConnection')->willReturn($this->createStub(Connection::class));

        $providers = $this->createStub(McpChatProviderConfig::class);
        $providers->method('candidates')->willReturn([['claude', ['system_prompt' => '']]]);
        $llm = $this->createStub(McpChatLlmClient::class);
        $llm->method('run')->willReturn('Seu pedido chega amanhã.');
        $toolbox = $this->createStub(McpChatToolbox::class);
        $toolbox->method('executor')->willReturn(static fn (): string => '');
        $toolbox->method('definitions')->willReturn([]);

        $service = new McpChatService(
            $em,
            $this->createStub(Security::class),
            $providers,
            $llm,
            $toolbox,
            new McpChatPrompts(),
            $this->createStub(McpChatTickets::class),
            logger: $logger,
        );
        $service->processQueuedChat(['task_id' => 56, 'interaction_id' => 342, 'company_id' => 1]);

        $lines = array_values(array_filter($logger->records, static fn (array $r): bool => $r[1] === 'McpChat latency'));
        self::assertCount(1, $lines);
        [$level, , $context] = $lines[0];
        self::assertSame('info', $level);
        self::assertSame(342, $context['interaction']);
        self::assertSame('customer', $context['channel']);
        self::assertSame('done', $context['outcome']);
        self::assertSame('claude', $context['provider']);
        self::assertSame(['queue_ms', 'burst_ms', 'context_ms', 'model_ms', 'send_ms', 'total_ms'], array_keys(array_diff_key($context, array_flip(['task', 'interaction', 'channel', 'outcome', 'provider', 'tools']))));
        self::assertGreaterThanOrEqual(4000, $context['queue_ms']);
        self::assertGreaterThanOrEqual($context['queue_ms'], $context['total_ms']);
    }
}
