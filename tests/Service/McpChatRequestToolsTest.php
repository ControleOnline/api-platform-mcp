<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Status;
use ControleOnline\Entity\Task;
use ControleOnline\Service\McpChatRequestTools;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

/** One request per subject in customer conversations (app-community#1797). */
final class McpChatRequestToolsTest extends TestCase
{
    public function testSeparateSubjectOpensARequestAnsweredInTheSameChannel(): void
    {
        $persisted = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function ($entity) use (&$persisted) {
            $persisted[] = $entity;
        });
        $statuses = $this->createStub(StatusService::class);
        $statuses->method('discoveryStatus')->willReturn($this->createStub(Status::class));

        $result = (new McpChatRequestTools($em, $statuses))->execute(McpChatRequestTools::OPEN, [
            'type' => 'support', 'title' => 'Cartão gratidão no financeiro', 'summary' => 'Aparece como pago.',
        ], $this->conversation(), $this->people(1));

        self::assertStringStartsWith('OK: request #', $result);
        $task = $persisted[0];
        self::assertInstanceOf(Task::class, $task);
        self::assertSame('support', $task->getType());
        self::assertSame(['5511999998888', 'conn:1'], $task->getAnnounce(true));
        self::assertSame('Cartão gratidão no financeiro', $task->getName());
    }

    public function testReopenOnlyARequestOfTheSameClient(): void
    {
        $other = $this->createStub(Task::class);
        $other->method('getClient')->willReturn($this->people(99));
        $other->method('getProvider')->willReturn($this->people(1));
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturn($other);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        $this->expectException(\InvalidArgumentException::class);
        (new McpChatRequestTools($em, $this->createStub(StatusService::class)))->execute(McpChatRequestTools::OPEN, [
            'type' => 'support', 'title' => 'T', 'summary' => 'S', 'reopen_id' => 5,
        ], $this->conversation(), $this->people(1));
    }

    private function conversation(): Task
    {
        $task = $this->createStub(Task::class);
        $task->method('getId')->willReturn(64);
        $task->method('getClient')->willReturn($this->people(7));
        $task->method('getAnnounce')->willReturn(['5511999998888', 'conn:1']);

        return $task;
    }

    private function people(int $id): People
    {
        $people = $this->createStub(People::class);
        $people->method('getId')->willReturn($id);

        return $people;
    }
}
