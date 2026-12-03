<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Customer channel (app-community#1797): one request per subject.
 * - find_requests: the other requests of this client with this company, so the AI checks for an
 *   existing one (to reopen) before opening a new one;
 * - open_separate_request: a different subject in the same conversation becomes its own request
 *   (or reopens one of the client's requests). Answers go to the same WhatsApp / e-mail.
 */
class McpChatRequestTools
{
    public const FIND = 'find_requests';
    public const OPEN = 'open_separate_request';
    public const NAMES = [self::FIND, self::OPEN];
    public const TYPES = ['support', 'relationship'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StatusService $statusService,
        private readonly ?TicketRulesService $ticketRules = null,
    ) {
    }

    /** @return list<array{name: string, description: string, schema: array<string, mixed>}> */
    public function definitions(): array
    {
        return [
            [
                'name' => self::FIND,
                'description' => 'List the other requests (tickets) of this client with the company: id, title, type, stage and '
                    . 'whether it is closed. Use it before opening a new request, to reopen an existing one on the same subject '
                    . 'instead of duplicating.',
                'schema' => ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Optional words of the title.'],
                ], 'additionalProperties' => false],
            ],
            [
                'name' => self::OPEN,
                'description' => 'When the customer brings a different subject from the one of this request, open it as its own '
                    . 'request (support or relationship) with a title and a summary for the team, or reopen an existing request '
                    . 'of this client (reopen_id from find_requests). Keep answering him here; tell him the request number.',
                'schema' => ['type' => 'object', 'properties' => [
                    'type' => ['type' => 'string', 'enum' => self::TYPES],
                    'title' => ['type' => 'string', 'description' => 'Short title (max 50 chars).'],
                    'summary' => ['type' => 'string', 'description' => 'What the customer needs on this subject, for the team.'],
                    'reopen_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Optional: request of this client to reopen.'],
                ], 'required' => ['type', 'title', 'summary'], 'additionalProperties' => false],
            ],
        ];
    }

    /** @param array<string, mixed> $args */
    public function execute(string $name, array $args, Task $conversation, People $company): string
    {
        $client = $conversation->getClient();
        if (!$client instanceof People) {
            throw new \InvalidArgumentException('This conversation has no client yet.');
        }

        return match ($name) {
            self::FIND => $this->find($conversation, $client, $company, trim((string) ($args['query'] ?? ''))),
            self::OPEN => $this->open($args, $conversation, $client, $company),
            default => throw new \InvalidArgumentException("Tool not available: {$name}"),
        };
    }

    private function find(Task $conversation, People $client, People $company, string $query): string
    {
        $qb = $this->em->getRepository(Task::class)->createQueryBuilder('t')
            ->leftJoin('t.taskStatus', 's')
            ->where('t.client = :client AND t.provider = :company AND t.id <> :current')
            ->andWhere('t.type IN (:types)')
            ->setParameter('client', $client)->setParameter('company', $company)
            ->setParameter('current', (int) $conversation->getId())->setParameter('types', self::TYPES)
            ->orderBy('t.id', 'DESC')->setMaxResults(15);
        if ($query !== '') {
            $qb->andWhere('t.name LIKE :q')->setParameter('q', '%' . $query . '%');
        }
        $rows = [];
        foreach ($qb->getQuery()->getResult() as $task) {
            if (!$task instanceof Task) {
                continue;
            }
            $status = $task->getTaskStatus();
            $rows[] = [
                'id' => (int) $task->getId(),
                'title' => (string) $task->getName(),
                'type' => (string) $task->getType(),
                'stage' => $status ? (string) $status->getStatus() : null,
                'closed' => $status ? in_array((string) $status->getRealStatus(), ['closed', 'canceled'], true) : false,
            ];
        }

        return $rows === []
            ? 'This client has no other request with the company.'
            : (string) json_encode(['requests' => $rows], JSON_UNESCAPED_UNICODE);
    }

    /** @param array<string, mixed> $args */
    private function open(array $args, Task $conversation, People $client, People $company): string
    {
        $type = (string) ($args['type'] ?? '');
        $title = trim((string) ($args['title'] ?? ''));
        $summary = trim((string) ($args['summary'] ?? ''));
        if (!in_array($type, self::TYPES, true) || $title === '' || $summary === '') {
            throw new \InvalidArgumentException('type (support|relationship), title and summary are required.');
        }

        $reopenId = (int) ($args['reopen_id'] ?? 0);
        if ($reopenId > 0) {
            $task = $this->em->getRepository(Task::class)->find($reopenId);
            if (!$task instanceof Task || (int) $task->getClient()?->getId() !== (int) $client->getId()
                || (int) $task->getProvider()?->getId() !== (int) $company->getId()) {
                throw new \InvalidArgumentException('reopen_id is not a request of this client: use find_requests.');
            }
            $task->setTaskStatus($this->statusService->discoveryStatus('open', 'open', (string) $task->getType()));
            $verb = 'reopened';
        } else {
            $task = new Task();
            $task->setType($type);
            $task->setName(mb_substr($title, 0, 50));
            $task->setRegisteredBy($company);
            $task->setClient($client);
            $task->setProvider($company);
            $task->setTaskStatus($this->statusService->discoveryStatus('open', 'open', $type));
            // Answers of the team reach the customer where he is talking now.
            $task->setAnnounce($conversation->getAnnounce(true));
            $this->em->persist($task);
            $verb = 'opened';
        }
        $this->em->flush();
        if (!$task->getTaskFor() && $this->ticketRules) {
            $responsible = $this->ticketRules->pickResponsible($task);
            if ($responsible) {
                $task->setTaskFor($responsible);
            }
        }
        $note = new TaskInteration();
        $note->setTask($task);
        $note->setRegisteredBy($company);
        $note->setType('comment');
        $note->setVisibility('private');
        $note->setBody(sprintf('[Assunto separado pela IA da conversa #%d] %s', $conversation->getId(), $summary));
        $note->setStatus('done');
        $note->setRead(0);
        $note->setNotified(0);
        $this->em->persist($note);
        $this->em->flush();

        return 'OK: request #' . $task->getId() . ' ' . $verb . ' (' . $type . ').';
    }
}
