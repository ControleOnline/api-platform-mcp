<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Phone;
use ControleOnline\Entity\Status;
use ControleOnline\Entity\Task;
use ControleOnline\Service\McpChatAdminTools;
use ControleOnline\Service\StatusService;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

/**
 * contact_phone of create_ticket_for_client: the number is a key (phone_number_unique), so it is looked up before
 * being created and a number of another people is not taken (api-platform-integration#130).
 */
final class McpChatAdminPhoneKeyTest extends TestCase
{
    private const ARGS = ['client_id' => 3, 'contact_id' => 10, 'type' => 'support', 'title' => 'T', 'summary' => 'S', 'contact_phone' => '(11) 90000-0002', 'confirm' => true];

    public function testANewNumberIsCreatedForTheContact(): void
    {
        [$tools, $persisted, $contact] = $this->tools(null);

        $result = $tools->execute(McpChatAdminTools::CREATE_TICKET, self::ARGS, new Task(), $this->people(1, 'Controle'), $this->people(7, 'Admin'));

        $phones = array_values(array_filter($persisted(), static fn (object $e): bool => $e instanceof Phone));
        self::assertCount(1, $phones);
        self::assertSame([55, 11, 900000002], [$phones[0]->getDdi(), $phones[0]->getDdd(), $phones[0]->getPhone()]);
        self::assertSame($contact, $phones[0]->getPeople());
        self::assertStringNotContainsString('WARNING', $result);
    }

    public function testTheNumberOfTheSamePeopleIsReused(): void
    {
        $existing = new Phone();
        [$tools, $persisted, $contact] = $this->tools($existing, ownerIsContact: true);

        $result = $tools->execute(McpChatAdminTools::CREATE_TICKET, self::ARGS, new Task(), $this->people(1, 'Controle'), $this->people(7, 'Admin'));

        self::assertSame([], array_filter($persisted(), static fn (object $e): bool => $e instanceof Phone));
        self::assertSame($contact, $existing->getPeople());
        self::assertStringStartsWith('OK: request #', $result);
        self::assertStringNotContainsString('WARNING', $result);
    }

    public function testAnOwnerlessNumberIsGivenToTheContact(): void
    {
        $existing = new Phone();
        [$tools, $persisted, $contact] = $this->tools($existing);

        $tools->execute(McpChatAdminTools::CREATE_TICKET, self::ARGS, new Task(), $this->people(1, 'Controle'), $this->people(7, 'Admin'));

        self::assertSame([], array_filter($persisted(), static fn (object $e): bool => $e instanceof Phone));
        self::assertSame($contact, $existing->getPeople());
    }

    public function testTheNumberOfAnotherPeopleIsNotTakenAndTheAnswerWarns(): void
    {
        $existing = new Phone();
        $other = $this->people(20, 'Outra pessoa');
        $existing->setPeople($other);
        [$tools, $persisted] = $this->tools($existing);

        $result = $tools->execute(McpChatAdminTools::CREATE_TICKET, self::ARGS, new Task(), $this->people(1, 'Controle'), $this->people(7, 'Admin'));

        self::assertSame([], array_filter($persisted(), static fn (object $e): bool => $e instanceof Phone));
        self::assertSame($other, $existing->getPeople());
        self::assertStringStartsWith('OK: request #', $result);
        self::assertStringContainsString('WARNING: the number 5511900000002 already belongs to Outra pessoa (#20) and was NOT added', $result);
    }

    private function people(int $id, string $name): People
    {
        $people = $this->createStub(People::class);
        $people->method('getId')->willReturn($id);
        $people->method('getName')->willReturn($name);
        $people->method('getPhone')->willReturn(new ArrayCollection());

        return $people;
    }

    /** @return array{0: McpChatAdminTools, 1: callable(): list<object>, 2: People} */
    private function tools(?Phone $existing, bool $ownerIsContact = false): array
    {
        $client = $this->people(3, 'Cliente');
        $contact = $this->people(10, 'Contato');
        if ($existing && $ownerIsContact) {
            $existing->setPeople($contact);
        }
        $persisted = [];
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturnCallback(static fn ($id) => match ((int) $id) { 3 => $client, 10 => $contact, default => null });
        $repository->method('findOneBy')->willReturnCallback(
            static fn (array $criteria) => $criteria === ['ddi' => 55, 'ddd' => 11, 'phone' => 900000002] ? $existing : null,
        );
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            if ($entity instanceof Task) {
                (new \ReflectionProperty(Task::class, 'id'))->setValue($entity, 90);
            }
            $persisted[] = $entity;
        });
        $statuses = $this->createStub(StatusService::class);
        $statuses->method('discoveryStatus')->willReturn(new Status());

        $tools = new class ($em, $statuses) extends McpChatAdminTools {
            public function __construct(EntityManagerInterface $em, StatusService $statuses)
            {
                parent::__construct($em, $statuses, null, static fn () => ['status' => 200, 'body' => []]);
            }

            protected function findRecentDuplicate(People $company, array $clients, string $type, string $name): ?Task
            {
                return null;
            }
        };

        return [$tools, static function () use (&$persisted): array { return $persisted; }, $contact];
    }
}
