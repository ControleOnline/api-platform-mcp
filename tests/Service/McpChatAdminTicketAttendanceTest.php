<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Phone;
use ControleOnline\Entity\Status;
use ControleOnline\Entity\Task;
use ControleOnline\Service\McpChatAdminTools;
use ControleOnline\Service\McpChatQueue;
use ControleOnline\Service\StatusService;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

/**
 * A request opened on behalf of a client is attended (the AI contacts him, or the team takes it) and is not
 * opened twice (app-community#1830).
 */
final class McpChatAdminTicketAttendanceTest extends TestCase
{
    private const ARGS = ['client_id' => 3, 'contact_id' => 10, 'type' => 'support', 'title' => 'Produtos mais vendidos', 'summary' => 'S', 'confirm' => true];

    public function testWithTheContactsWhatsAppTheAiMakesTheFirstContact(): void
    {
        $queue = $this->createMock(McpChatQueue::class);
        $queue->expects(self::once())->method('add')->with(self::callback(
            static fn (array $job): bool => $job['trigger'] === 'assign' && $job['channel'] === 'customer' && $job['company_id'] === 1,
        ));
        [$tools, $created] = $this->tools($queue, contactPhone: true);

        $result = $tools->execute(McpChatAdminTools::CREATE_TICKET, self::ARGS, new Task(), $this->people(1, 'Controle'), $this->people(7, 'Luiz'));

        self::assertStringContainsString('The AI makes the first contact', $result);
        self::assertSame('auto', $created()->getAiAgent());
    }

    public function testWithoutAWayToReachTheContactTheTeamAttends(): void
    {
        $queue = $this->createMock(McpChatQueue::class);
        $queue->expects(self::never())->method('add');
        [$tools, $created] = $this->tools($queue, contactPhone: false);

        $result = $tools->execute(McpChatAdminTools::CREATE_TICKET, self::ARGS, new Task(), $this->people(1, 'Controle'), $this->people(7, 'Luiz'));

        self::assertStringContainsString('the team attends it', $result);
        self::assertNull($created()->getAiAgent());
    }

    public function testTheSameRequestIsNotOpenedTwice(): void
    {
        $queue = $this->createMock(McpChatQueue::class);
        $queue->expects(self::never())->method('add');
        $existing = new Task();
        (new \ReflectionProperty(Task::class, 'id'))->setValue($existing, 75);
        [$tools, $created] = $this->tools($queue, contactPhone: true, duplicate: $existing);

        $result = $tools->execute(McpChatAdminTools::CREATE_TICKET, self::ARGS, new Task(), $this->people(1, 'Controle'), $this->people(7, 'Luiz'));

        self::assertStringContainsString('request #75 was already open', $result);
        self::assertNull($created(), 'nothing persisted');
    }

    private function people(int $id, string $name, bool $phone = false): People
    {
        $people = $this->createStub(People::class);
        $people->method('getId')->willReturn($id);
        $people->method('getName')->willReturn($name);
        $phones = [];
        if ($phone) {
            $p = $this->createStub(Phone::class);
            $p->method('getDdi')->willReturn(55);
            $p->method('getDdd')->willReturn(11);
            $p->method('getPhone')->willReturn(999990000);
            $phones[] = $p;
        }
        $people->method('getPhone')->willReturn(new ArrayCollection($phones));

        return $people;
    }

    /** @return array{0: McpChatAdminTools, 1: callable(): ?Task} */
    private function tools(McpChatQueue $queue, bool $contactPhone, ?Task $duplicate = null): array
    {
        $client = $this->people(3, 'Gyros');
        $contact = $this->people(10, 'Leandro', $contactPhone);
        $task = null;
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturnCallback(static fn ($id) => match ((int) $id) { 3 => $client, 10 => $contact, default => null });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$task): void {
            if ($entity instanceof Task) {
                $entity->setAiAgent('auto'); // TaskService::prePersist: the company's AI attends first
                (new \ReflectionProperty(Task::class, 'id'))->setValue($entity, 90);
                $task = $entity;
            }
        });
        $statuses = $this->createStub(StatusService::class);
        $statuses->method('discoveryStatus')->willReturn(new Status());

        $tools = new class ($duplicate, $em, $statuses, $queue) extends McpChatAdminTools {
            public function __construct(private ?Task $duplicate, EntityManagerInterface $em, StatusService $statuses, McpChatQueue $queue)
            {
                parent::__construct($em, $statuses, null, static fn () => ['status' => 200, 'body' => []], null, null, $queue);
            }

            protected function findRecentDuplicate(People $company, array $clients, string $type, string $name): ?Task
            {
                return $this->duplicate;
            }
        };

        return [$tools, static function () use (&$task): ?Task { return $task; }];
    }
}
