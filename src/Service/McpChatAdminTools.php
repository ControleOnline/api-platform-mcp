<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleLink;
use ControleOnline\Entity\Phone;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use Doctrine\ORM\EntityManagerInterface;

/**
 * MCP tools of the platform's super admin (app-community#1779 / #1780, served by the MCP since #1878):
 * - find_client: companies / people by name, CNPJ/CPF or phone;
 * - create_ticket_for_client: opens a support / relationship request on behalf of a client.
 * The attendance AI calls them through the MCP server, running as the super admin himself on a verified channel;
 * its MCP client (McpChatToolbox) fills conversation_id so the request reuses the WhatsApp connection of the
 * conversation. GitHub, the ticket managers and Paperclip are MCP tools too (McpGithubTools, McpPaperclipTools).
 * Creating anything requires confirm=true.
 */
class McpChatAdminTools implements McpToolProviderInterface
{
    public const FIND_CLIENT = 'find_client';
    public const CREATE_TICKET = 'create_ticket_for_client';
    public const NAMES = [self::FIND_CLIENT, self::CREATE_TICKET];
    /** Argument the AI's MCP client fills with the conversation it is answering (never chosen by the model). */
    public const CONVERSATION_ARG = 'conversation_id';
    public const TICKET_TYPES = ['support', 'relationship'];
    /**
     * app-community#1816: an explicit order of the super admin is already his confirmation; asking again annoyed
     * him ("se eu pedi é porque é pra abrir... é chato demais ficar toda hora confirmando").
     */
    public const CONFIRM_RULE = 'If the super admin himself asked for it (his own message says what to create or change), '
        . 'that request IS the confirmation: call with confirm=true right away, without asking again. Ask first only when '
        . 'you are the one proposing it or something essential is missing. Call it once per item: the result says whether '
        . 'it was created; never call it again for the same item, and never say it was created without an OK result.';
    public const CONFIRM_PARAM = 'true when the super admin asked for it himself or confirmed your summary.';
    /** Screen of the request ({id}); env TICKET_URL overrides (app-community#1785). */
    public const DEFAULT_TICKET_URL = 'https://ia.controleonline.com/ticket/{id}';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StatusService $statusService,
        private readonly ?TicketRulesService $ticketRules = null,
        private readonly ?McpChatQueue $queue = null,
        private readonly ?PeopleRoleService $roles = null,
    ) {
    }

    public function definitions(bool $writeEnabled): array
    {
        if ($this->superAdmin() === null) {
            return [];
        }
        $tools = [];
        foreach ($this->toolDefinitions() as $tool) {
            if ($tool['name'] === self::CREATE_TICKET && !$writeEnabled) {
                continue;
            }
            $schema = $tool['schema'];
            if ($tool['name'] === self::CREATE_TICKET) {
                $schema['properties'][self::CONVERSATION_ARG] = ['type' => 'integer', 'minimum' => 1,
                    'description' => 'Optional: WhatsApp conversation (request id) of the super admin whose connection sends the answers.'];
            }
            $tools[] = ['name' => $tool['name'], 'description' => $tool['description'], 'inputSchema' => $schema];
        }

        return $tools;
    }

    public function call(string $name, array $arguments, bool $writeEnabled): mixed
    {
        $admin = $this->superAdmin();
        if ($admin === null) {
            throw new \InvalidArgumentException('Only the platform super admin may use this tool.');
        }
        if ($name === self::CREATE_TICKET && !$writeEnabled) {
            throw new \InvalidArgumentException('Write operations are disabled.');
        }
        $conversation = null;
        $id = (int) ($arguments[self::CONVERSATION_ARG] ?? 0);
        unset($arguments[self::CONVERSATION_ARG]);
        if ($id > 0) {
            $conversation = $this->em->getRepository(Task::class)->find($id);
            // Only a conversation of the super admin himself: its connection is the one answering him.
            if (!$conversation instanceof Task || $conversation->getClient()?->getId() !== $admin->getId()) {
                throw new \InvalidArgumentException('conversation_id is not a conversation of yours.');
            }
        }
        $company = $conversation?->getProvider() ?? $this->roles?->getMainCompany();
        if (!$company instanceof People) {
            throw new \RuntimeException('Main company not found.');
        }

        return $this->execute($name, $arguments, $conversation, $company, $admin);
    }

    private function superAdmin(): ?People
    {
        $people = $this->roles?->getCurrentPeople();

        return $people instanceof People && $this->roles->isSuperAdmin($people) ? $people : null;
    }

    /** @return list<array{name: string, description: string, schema: array<string, mixed>}> */
    public function toolDefinitions(): array
    {
        return [
            [
                'name' => self::FIND_CLIENT,
                'description' => 'Super admin only: find companies or people of the platform by name, CNPJ/CPF or phone '
                    . '(returns up to 8 with people_id; companies come with their contacts: people_id, name, link and '
                    . 'whether they have WhatsApp). Use it before creating a request on behalf of a client.',
                'schema' => ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Name, CNPJ/CPF or phone of the client.'],
                ], 'required' => ['query'], 'additionalProperties' => false],
            ],
            [
                'name' => self::CREATE_TICKET,
                'description' => 'Super admin only: open a support or relationship (sales) request on behalf of a client. '
                    . 'When he says who asked for it (a contact of the client), pass contact_id: the request is opened '
                    . 'for that contact (the client goes in the notes) and its answers go to his WhatsApp. ' . self::CONFIRM_RULE . ' Then send him the '
                    . 'link of the request returned by the tool.',
                'schema' => ['type' => 'object', 'properties' => [
                    'client_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'people_id from find_client.'],
                    'contact_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Optional: people_id of the contact who asked (from the contacts of find_client).'],
                    'contact_phone' => ['type' => 'string', 'description' => 'Optional: WhatsApp of the contact (with DDD) when he has none registered.'],
                    'type' => ['type' => 'string', 'enum' => self::TICKET_TYPES],
                    'title' => ['type' => 'string', 'description' => 'Short title (max 50 chars).'],
                    'summary' => ['type' => 'string', 'description' => 'What the client needs, for the team.'],
                    'confirm' => ['type' => 'boolean', 'description' => self::CONFIRM_PARAM],
                ], 'required' => ['client_id', 'type', 'title', 'summary', 'confirm'], 'additionalProperties' => false],
            ],
        ];
    }

    /** @param array<string, mixed> $args */
    public function execute(string $name, array $args, ?Task $task, People $company, People $admin): string
    {
        return match ($name) {
            self::FIND_CLIENT => $this->findClient((string) ($args['query'] ?? '')),
            self::CREATE_TICKET => $this->createTicket($args, $task, $company, $admin),
            default => throw new \InvalidArgumentException("Tool not available: {$name}"),
        };
    }

    private function findClient(string $query): string
    {
        $query = trim($query);
        if (mb_strlen($query) < 3) {
            throw new \InvalidArgumentException('Give at least 3 characters of the name, document or phone.');
        }
        $digits = preg_replace('/\D+/', '', $query) ?? '';
        $qb = $this->em->getRepository(People::class)->createQueryBuilder('p')
            ->select('DISTINCT p')
            ->setMaxResults(8);
        if (strlen($digits) >= 8 && strlen($digits) === strlen(preg_replace('/[\s().+\/-]+/', '', $query) ?? '')) {
            // Document (CPF/CNPJ) or phone.
            $qb->leftJoin('p.document', 'd')->leftJoin('p.phone', 'ph')
                ->where('d.document = :doc OR CONCAT(ph.ddd, ph.phone) LIKE :phone')
                ->setParameter('doc', $digits)
                ->setParameter('phone', '%' . substr($digits, -9));
        } else {
            $qb->where('p.name LIKE :q OR p.alias LIKE :q')->setParameter('q', '%' . $query . '%');
        }
        $rows = [];
        foreach ($qb->getQuery()->getResult() as $people) {
            if ($people instanceof People) {
                $row = [
                    'people_id' => (int) $people->getId(),
                    'name' => (string) $people->getName(),
                    'alias' => (string) $people->getAlias(),
                    'type' => (string) $people->getPeopleType(),
                    'whatsapp' => self::phones($people) !== [],
                ];
                if ($people->getPeopleType() === 'J') {
                    $row['contacts'] = $this->contacts($people);
                }
                $rows[] = $row;
            }
        }

        return $rows === []
            ? 'No company or person found for "' . $query . '". Ask for another name, the CNPJ or the phone.'
            : (string) json_encode(['clients' => $rows], JSON_UNESCAPED_UNICODE);
    }

    /** @param array<string, mixed> $args */
    private function createTicket(array $args, ?Task $conversation, People $company, People $admin): string
    {
        $type = (string) ($args['type'] ?? '');
        $title = trim((string) ($args['title'] ?? ''));
        $summary = trim((string) ($args['summary'] ?? ''));
        if (!in_array($type, self::TICKET_TYPES, true) || $title === '' || $summary === '') {
            throw new \InvalidArgumentException('type (support|relationship), title and summary are required.');
        }
        $client = $this->em->getRepository(People::class)->find((int) ($args['client_id'] ?? 0));
        if (!$client instanceof People) {
            throw new \InvalidArgumentException('client_id not found: use find_client first.');
        }
        $contact = null;
        if (!empty($args['contact_id'])) {
            $contact = $this->em->getRepository(People::class)->find((int) $args['contact_id']);
            if (!$contact instanceof People) {
                throw new \InvalidArgumentException('contact_id not found: use the contacts of find_client.');
            }
        }
        $newPhone = self::normalizePhone((string) ($args['contact_phone'] ?? ''));
        if (($args['contact_phone'] ?? '') !== '' && $newPhone === null) {
            throw new \InvalidArgumentException('contact_phone must have DDD and number (10 or 11 digits, or 55 + DDD + number).');
        }
        $phones = $contact ? self::phones($contact) : [];
        if ($newPhone !== null && !in_array($newPhone, $phones, true)) {
            $phones[] = $newPhone;
        }
        $whom = $contact ? ', contact ' . $contact->getName() . ($phones !== [] ? ' (WhatsApp ' . implode(', ', $phones) . ')' : ' (NO WhatsApp: answers will not reach him; ask for his number in contact_phone)') : '';
        if (($args['confirm'] ?? false) !== true) {
            return 'NOT CREATED. Confirm with the super admin first: client ' . $client->getName() . " (#{$client->getId()}){$whom}, "
                . ($type === 'support' ? 'suporte' : 'comercial') . ", \"{$title}\". Then call again with confirm=true.";
        }
        // The same request asked again (or a retry after a failure) returns the one already open (app-community#1830).
        $duplicate = $this->findRecentDuplicate($company, array_values(array_filter([$contact, $client])), $type, mb_substr($title, 0, 50));
        if ($duplicate instanceof Task) {
            return 'OK: request #' . $duplicate->getId() . ' was already open for this client with this title (not opened again). '
                . 'Link (send it to the super admin): ' . self::ticketUrl((int) $duplicate->getId());
        }
        $phoneWarning = '';
        if ($contact && $newPhone !== null && !in_array($newPhone, self::phones($contact), true)) {
            $phoneWarning = $this->addPhone($contact, $newPhone);
        }

        $task = new Task();
        $task->setType($type);
        $task->setName(mb_substr($title, 0, 50));
        $task->setRegisteredBy($admin);
        // The request is the contact's (his WhatsApp gets the answers); without a contact, the client's.
        $task->setClient($contact ?? $client);
        $task->setProvider($company);
        $task->setTaskStatus($this->statusService->discoveryStatus('open', 'open', $type));
        if ($phones !== []) {
            // Public answers of the request go to the contact's WhatsApp, through the connection of this conversation.
            $announce = $phones;
            foreach ((array) $conversation?->getAnnounce(true) as $value) {
                if (is_string($value) && str_starts_with($value, TaskInterationService::CONNECTION_MARKER)) {
                    $announce[] = $value;
                }
            }
            $task->setAnnounce($announce);
        }
        $this->em->persist($task);
        $this->em->flush();
        if (!$task->getTaskFor() && $this->ticketRules) {
            $responsible = $this->ticketRules->pickResponsible($task);
            if ($responsible) {
                $task->setTaskFor($responsible);
            }
        }
        $note = new TaskInteration();
        $note->setTask($task);
        // Written as the company (its AI): the super admin is not necessarily a responder of the request.
        $note->setRegisteredBy($company);
        $note->setType('comment');
        $note->setVisibility('private');
        $note->setBody(sprintf(
            '[Aberto por %s via %s%s] %s',
            $admin->getName(),
            $conversation?->getId() ? 'IA, conversa #' . $conversation->getId() : 'MCP',
            $contact ? ', solicitado por ' . $contact->getName() . ' (' . $client->getName() . ')' : '',
            $summary,
        ));
        $note->setStatus('done');
        $note->setRead(0);
        $note->setNotified(0);
        $this->em->persist($note);
        $this->em->flush();
        $attending = $this->startAttendance($task, $company, $phones !== []);

        return 'OK: request #' . $task->getId() . ' (' . ($type === 'support' ? 'suporte' : 'comercial') . ') opened for '
            . ($contact ? $contact->getName() . ' (' . $client->getName() . ')' : $client->getName()) . ($task->getTaskFor() ? ', responsible ' . $task->getTaskFor()->getName() : '')
            . ($contact && $phones !== [] ? '. The answers go to the WhatsApp of ' . $contact->getName()
                . ' (Meta only delivers free messages up to 24h after his last message to us)' : '')
            . $attending
            . '. Link (send it to the super admin): ' . self::ticketUrl((int) $task->getId())
            . $phoneWarning;
    }

    /**
     * Someone must act on a request opened on behalf of a client (app-community#1830): nobody writes on it, so an AI
     * that only answers incoming messages would leave it untouched. With the contact's WhatsApp the AI makes the first
     * contact now (as "Acionar IA" does); without a way to reach him, the request goes to the team.
     */
    private function startAttendance(Task $task, People $company, bool $reachable): string
    {
        if (!$task->getAiAgent()) {
            return '';
        }
        if ($reachable && $this->queue !== null) {
            $this->queue->add([
                'action' => 'mcp_chat',
                'channel' => McpChatToolbox::CHANNEL_CUSTOMER,
                'trigger' => 'assign',
                'task_id' => $task->getId(),
                'interaction_id' => 0,
                'provider' => $task->getAiAgent() !== 'auto' ? $task->getAiAgent() : null,
                'company_id' => $company->getId(),
            ], $company, null);

            return '. The AI makes the first contact with him now';
        }
        $task->setAiAgent(null);
        $this->em->flush();

        return '. No WhatsApp to reach him: the team attends it' . ($task->getTaskFor() ? '' : ' (no responsible by the rules yet: tell the super admin)');
    }

    /** @param list<People> $clients */
    protected function findRecentDuplicate(People $company, array $clients, string $type, string $name): ?Task
    {
        $found = $this->em->getRepository(Task::class)->createQueryBuilder('t')
            ->innerJoin('t.taskStatus', 's')
            ->where('t.provider = :company AND t.client IN (:clients) AND t.type = :type AND t.name = :name')
            ->andWhere('s.realStatus IN (:open) AND t.createdAt >= :since')
            ->setParameter('company', $company)->setParameter('clients', $clients)->setParameter('type', $type)
            ->setParameter('name', $name)->setParameter('open', ['open', 'pending'])
            ->setParameter('since', new \DateTime('-24 hours'))
            ->orderBy('t.id', 'DESC')->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();

        return $found instanceof Task ? $found : null;
    }

    public static function ticketUrl(int $id): string
    {
        $base = self::env('TICKET_URL') ?: self::DEFAULT_TICKET_URL;

        return str_contains($base, '{id}') ? str_replace('{id}', (string) $id, $base) : rtrim($base, '/') . '/' . $id;
    }

    /** WhatsApp numbers of a person (DDI + DDD + number). @return list<string> */
    public static function phones(People $people): array
    {
        $out = [];
        foreach ($people->getPhone() ?? [] as $phone) {
            if ($phone instanceof Phone && $phone->getPhone() > 0) {
                $out[] = $phone->getDdi() . $phone->getDdd() . $phone->getPhone();
            }
        }

        return array_values(array_unique($out));
    }

    /** "(11) 91234-5678", "5511912345678" -> "5511912345678"; null when it is not a Brazilian mobile/landline. */
    public static function normalizePhone(string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) === 10 || strlen($digits) === 11) {
            $digits = '55' . $digits;
        }

        return preg_match('/^55\d{10,11}$/', $digits) === 1 ? $digits : null;
    }

    /**
     * The number is a key: it belongs to one people only (phone_number_unique, api-platform-integration#130).
     * An existing row is reused; a number of another people is not taken. Returns the warning for the tool's answer.
     */
    private function addPhone(People $people, string $digits): string
    {
        $criteria = ['ddi' => (int) substr($digits, 0, 2), 'ddd' => (int) substr($digits, 2, 2), 'phone' => (int) substr($digits, 4)];
        $phone = $this->em->getRepository(Phone::class)->findOneBy($criteria);
        if ($phone instanceof Phone) {
            $owner = $phone->getPeople();
            if ($owner instanceof People && $owner->getId() !== $people->getId()) {
                return ' WARNING: the number ' . $digits . ' already belongs to ' . $owner->getName() . ' (#' . $owner->getId()
                    . ') and was NOT added to ' . $people->getName() . '; tell the super admin.';
            }
            if (!$owner instanceof People) {
                $phone->setPeople($people);
                $people->getPhone()?->add($phone);
            }

            return '';
        }
        $phone = new Phone();
        $phone->setDdi($criteria['ddi']);
        $phone->setDdd($criteria['ddd']);
        $phone->setPhone($criteria['phone']);
        $phone->setPeople($people);
        $this->em->persist($phone);
        $people->getPhone()?->add($phone);

        return '';
    }

    /** People linked to a company (employees, owners...), up to 15. @return list<array<string, mixed>> */
    private function contacts(People $company): array
    {
        $out = [];
        $links = $this->em->getRepository(PeopleLink::class)->findBy(['company' => $company, 'enable' => true], null, 15);
        foreach ($links as $link) {
            $people = $link->getPeople();
            if ($people instanceof People && $people->getId() !== $company->getId()) {
                $out[] = [
                    'people_id' => (int) $people->getId(),
                    'name' => trim($people->getName() . ' ' . $people->getAlias()),
                    'link' => (string) $link->getLinkType(),
                    'whatsapp' => self::phones($people) !== [],
                ];
            }
        }

        return $out;
    }

    /** The model sometimes sends the line breaks escaped ("\\n"), which the managers show literally (#1818, #1819). */
    public static function realLineBreaks(string $body): string
    {
        return str_contains($body, "\n") ? $body : str_replace(['\\r\\n', '\\n'], "\n", $body);
    }

    private static function env(string $key): string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return is_string($value) ? trim($value) : '';
    }
}
