<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleLink;
use ControleOnline\Entity\Phone;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Tools of the customer channel offered only to the platform's super admin on a verified channel
 * (WhatsApp), app-community#1779 / #1780:
 * - find_client: companies / people by name, CNPJ/CPF or phone;
 * - create_ticket_for_client: opens a support / relationship request on behalf of a client;
 * - create_github_issue: opens a task in a ControleOnline GitHub repository (token only on the server,
 *   env GITHUB_ISSUES_TOKEN).
 * Creating anything requires confirm=true, which the instructions tell the AI to set only after the
 * super admin confirmed the summary in the conversation.
 */
class McpChatAdminTools
{
    public const FIND_CLIENT = 'find_client';
    public const CREATE_TICKET = 'create_ticket_for_client';
    public const CREATE_ISSUE = 'create_github_issue';
    public const LIST_ISSUES = 'github_issues';
    public const NAMES = [self::FIND_CLIENT, self::CREATE_TICKET, self::CREATE_ISSUE, self::LIST_ISSUES, ...McpChatPaperclipTools::NAMES];
    public const TICKET_TYPES = ['support', 'relationship'];
    public const DEFAULT_REPO = 'app-community';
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

    /** @var callable(string, string, array<string, mixed>): array{status: int, body: array<string, mixed>} */
    private $http;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StatusService $statusService,
        private readonly ?TicketRulesService $ticketRules = null,
        ?callable $http = null,
        private readonly ?McpChatPaperclipTools $paperclip = null,
        private readonly ?McpTicketManager $ticketManager = null,
        private readonly ?McpChatQueue $queue = null,
    ) {
        $this->http = $http ?? self::githubRequest(...);
    }

    /** @return list<array{name: string, description: string, schema: array<string, mixed>}> */
    public function definitions(bool $githubEnabled, ?People $company = null): array
    {
        // Ticket manager chosen by the company (app-community#1819); null = platform GitHub.
        $manager = $this->ticketManager?->configured($company)['manager'] ?? null;
        $tools = [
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
        if ($manager !== null && $manager !== 'github') {
            $tools[] = [
                'name' => self::CREATE_ISSUE,
                'description' => 'Super admin only: open a task in ' . McpTicketManager::label($manager) . ', the ticket manager '
                    . 'configured for the AI, to fix or improve the system. ' . self::CONFIRM_RULE . ' Answer with the task link.',
                'schema' => ['type' => 'object', 'properties' => [
                    'title' => ['type' => 'string'],
                    'body' => ['type' => 'string', 'description' => 'What happens, steps to reproduce, expected behavior. Use real line breaks.'],
                    'confirm' => ['type' => 'boolean', 'description' => self::CONFIRM_PARAM],
                ], 'required' => ['title', 'body', 'confirm'], 'additionalProperties' => false],
            ];
        }
        if ($githubEnabled) {
            $tools[] = [
                'name' => self::LIST_ISSUES,
                'description' => 'Super admin only: count and list the GitHub issues of ControleOnline (open by default). Without a '
                    . 'repository it searches the whole organization. Answer with the total and the most recent ones (number, '
                    . 'title, repository, link).',
                'schema' => ['type' => 'object', 'properties' => [
                    'repository' => ['type' => 'string', 'description' => 'Optional: any ControleOnline repository, e.g. app-community, api-community, api-platform-*, ui-*, lave-go, lave-go-api, app-lave-go.'],
                    'state' => ['type' => 'string', 'enum' => ['open', 'closed']],
                    'query' => ['type' => 'string', 'description' => 'Optional words to search in title/body.'],
                    'label' => ['type' => 'string', 'description' => 'Optional label.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
                ], 'additionalProperties' => false],
            ];
        }
        if ($manager === 'github' || ($manager === null && $githubEnabled)) {
            $tools[] = [
                'name' => self::CREATE_ISSUE,
                'description' => 'Super admin only: open a task (issue) in a ' . ($manager === 'github' ? 'GitHub repository of the ticket manager configured for the AI' : 'ControleOnline GitHub repository') . ' to fix the system. '
                    . ($manager === 'github' ? 'Default: the configured repository. ' : 'Default repository app-community. ') . self::CONFIRM_RULE . ' Answer with the issue link.',
                'schema' => ['type' => 'object', 'properties' => [
                    'repository' => ['type' => 'string', 'description' => 'Any ControleOnline repository: app-community (default), api-community, api-platform-*, ui-*, or a client system such as lave-go, lave-go-api, app-lave-go.'],
                    'title' => ['type' => 'string'],
                    'body' => ['type' => 'string', 'description' => 'What happens, steps to reproduce, expected behavior. Use real line breaks.'],
                    'confirm' => ['type' => 'boolean', 'description' => self::CONFIRM_PARAM],
                ], 'required' => ['title', 'body', 'confirm'], 'additionalProperties' => false],
            ];
        }

        // Paperclip, where the AI agents work the GitHub issues (app-community#1781).
        if ($this->paperclip !== null && McpChatPaperclipTools::enabled()) {
            array_push($tools, ...$this->paperclip->definitions());
        }

        return $tools;
    }

    public static function githubEnabled(): bool
    {
        return self::env('GITHUB_ISSUES_TOKEN') !== '';
    }

    /** @param array<string, mixed> $args */
    public function execute(string $name, array $args, Task $task, People $company, People $admin): string
    {
        return match ($name) {
            self::FIND_CLIENT => $this->findClient((string) ($args['query'] ?? '')),
            self::CREATE_TICKET => $this->createTicket($args, $task, $company, $admin),
            self::CREATE_ISSUE => $this->createIssue($args, $task, $admin, $company),
            self::LIST_ISSUES => self::githubEnabled() ? $this->listIssues($args) : throw new \InvalidArgumentException('GitHub is not configured on this server.'),
            McpChatPaperclipTools::ISSUES, McpChatPaperclipTools::ISSUE, McpChatPaperclipTools::RUNS, McpChatPaperclipTools::COMMENT,
            McpChatPaperclipTools::UPDATE, McpChatPaperclipTools::CREATE => $this->paperclip !== null && McpChatPaperclipTools::enabled()
                ? $this->paperclip->execute($name, $args, $task, $admin)
                : throw new \InvalidArgumentException('Paperclip is not configured on this server.'),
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
    private function createTicket(array $args, Task $conversation, People $company, People $admin): string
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
            foreach ((array) $conversation->getAnnounce(true) as $value) {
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
            '[Aberto por %s via IA, conversa #%d%s] %s',
            $admin->getName(),
            $conversation->getId(),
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

    /** @param array<string, mixed> $args */
    private function createIssue(array $args, Task $conversation, People $admin, ?People $company = null): string
    {
        $target = $this->ticketManager?->configured($company);
        if ($target !== null) {
            return $this->createInManager($target, $args, $conversation, $admin);
        }
        $repo = trim((string) ($args['repository'] ?? '')) ?: self::DEFAULT_REPO;
        if (!self::allowedRepository($repo)) {
            throw new \InvalidArgumentException('Repository name invalid: use the name of a ControleOnline repository, e.g. app-community or lave-go.');
        }
        $title = trim((string) ($args['title'] ?? ''));
        $body = trim((string) ($args['body'] ?? ''));
        if ($title === '' || $body === '') {
            throw new \InvalidArgumentException('title and body are required.');
        }
        if (($args['confirm'] ?? false) !== true) {
            return "NOT CREATED. If the super admin asked for it himself, call again now with confirm=true; otherwise confirm with him first: {$repo}, \"{$title}\".";
        }
        // app-community#1816: the same issue was created twice in a row (#1816 and #1817). An open issue with the same
        // title created in the last 24 h is returned instead of a duplicate.
        $existing = $this->recentIssue($repo, $title);
        if ($existing !== null) {
            return 'ALREADY EXISTS (not created again): issue #' . $existing['number'] . ': ' . $existing['html_url'];
        }
        // The model sometimes sends the line breaks escaped ("\\n"), which GitHub shows literally (#1818, #1819).
        if (!str_contains($body, "\n")) {
            $body = str_replace(['\\r\\n', '\\n'], "\n", $body);
        }
        $body .= sprintf("\n\n---\nAberta por %s pelo atendimento (IA), conversa #%d.", $admin->getName(), $conversation->getId());
        $response = ($this->http)('POST', "/repos/ControleOnline/{$repo}/issues", ['title' => mb_substr($title, 0, 200), 'body' => $body]);
        if ($response['status'] !== 201 || empty($response['body']['number'])) {
            throw new \RuntimeException('GitHub did not create the issue (HTTP ' . $response['status'] . ').');
        }

        return 'OK: issue #' . $response['body']['number'] . ' created: ' . ($response['body']['html_url'] ?? '');
    }

    /**
     * Task in the ticket manager configured by the company: GitHub, Jira, Trello or Notion (app-community#1819).
     *
     * @param array{manager: string, settings: array<string, string>} $target
     */
    private function createInManager(array $target, array $args, Task $conversation, People $admin): string
    {
        $label = McpTicketManager::label($target['manager']);
        $title = trim((string) ($args['title'] ?? ''));
        $body = self::realLineBreaks(trim((string) ($args['body'] ?? '')));
        if ($title === '' || $body === '') {
            throw new \InvalidArgumentException('title and body are required.');
        }
        if (($args['confirm'] ?? false) !== true) {
            return "NOT CREATED. If the super admin asked for it himself, call again now with confirm=true; otherwise confirm with him first: {$label}, \"{$title}\".";
        }
        $body .= sprintf("\n\n---\nAberta por %s pelo atendimento (IA), conversa #%d.", $admin->getName(), $conversation->getId());
        $repository = $target['manager'] === 'github' ? (trim((string) ($args['repository'] ?? '')) ?: null) : null;
        $created = $this->ticketManager->create($target, $title, $body, $repository);

        return "OK: task {$created['id']} created in {$label}: {$created['url']}";
    }

    /** The model sometimes sends the line breaks escaped ("\\n"), which the managers show literally (#1818, #1819). */
    public static function realLineBreaks(string $body): string
    {
        return str_contains($body, "\n") ? $body : str_replace(['\\r\\n', '\\n'], "\n", $body);
    }

    /**
     * Open issue of the repository with the same title created in the last 24 hours (app-community#1816).
     *
     * @return array{number: int, html_url: string}|null
     */
    private function recentIssue(string $repo, string $title): ?array
    {
        $since = gmdate('Y-m-d\\TH:i:s\\Z', time() - 86400);
        $response = ($this->http)('GET', "/repos/ControleOnline/{$repo}/issues?" . http_build_query(
            ['state' => 'open', 'sort' => 'created', 'direction' => 'desc', 'since' => $since, 'per_page' => 30]), []);
        $wanted = mb_strtolower(trim(mb_substr($title, 0, 200)));
        foreach ($response['status'] === 200 ? (array) $response['body'] : [] as $issue) {
            if (is_array($issue) && !isset($issue['pull_request']) && ($issue['created_at'] ?? '') >= $since
                && mb_strtolower(trim((string) ($issue['title'] ?? ''))) === $wanted) {
                return ['number' => (int) $issue['number'], 'html_url' => (string) ($issue['html_url'] ?? '')];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $args */
    private function listIssues(array $args): string
    {
        $repo = trim((string) ($args['repository'] ?? ''));
        if ($repo !== '' && !self::allowedRepository($repo)) {
            throw new \InvalidArgumentException('Repository name invalid: use the name of a ControleOnline repository, e.g. app-community or lave-go.');
        }
        $state = ($args['state'] ?? 'open') === 'closed' ? 'closed' : 'open';
        $terms = ['is:issue', 'is:' . $state, $repo !== '' ? 'repo:ControleOnline/' . $repo : 'org:ControleOnline'];
        $label = trim((string) ($args['label'] ?? ''));
        if ($label !== '') {
            $terms[] = 'label:"' . str_replace('"', '', $label) . '"';
        }
        $words = trim(str_replace(['"', ':'], ' ', (string) ($args['query'] ?? '')));
        if ($words !== '') {
            $terms[] = $words;
        }
        $limit = max(1, min(20, (int) ($args['limit'] ?? 10)));
        $response = ($this->http)('GET', '/search/issues?' . http_build_query(['q' => implode(' ', $terms), 'sort' => 'updated', 'order' => 'desc', 'per_page' => $limit]), []);
        if ($response['status'] !== 200) {
            throw new \RuntimeException('GitHub did not answer the search (HTTP ' . $response['status'] . ').');
        }
        $items = [];
        foreach ((array) ($response['body']['items'] ?? []) as $i) {
            $items[] = [
                'number' => $i['number'] ?? null,
                'title' => $i['title'] ?? null,
                'repository' => basename((string) ($i['repository_url'] ?? '')),
                'updated' => $i['updated_at'] ?? null,
                'link' => $i['html_url'] ?? null,
            ];
        }

        return (string) json_encode(['state' => $state, 'total' => (int) ($response['body']['total_count'] ?? 0), 'latest' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function allowedRepository(string $repo): bool
    {
        // Any repository of the ControleOnline organization (the token only reaches it): app-community, the
        // api-platform-* / ui-* modules, client systems such as lave-go, lave-go-api, app-lave-go (app-community#1796).
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/', $repo) === 1 && !str_contains($repo, '..');
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public static function githubRequest(string $method, string $path, array $payload): array
    {
        $options = [
            'timeout' => 20,
            'http_errors' => false,
            'headers' => [
                'Authorization' => 'Bearer ' . self::env('GITHUB_ISSUES_TOKEN'),
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2022-11-28',
                'User-Agent' => 'ControleOnline-Api',
            ],
        ];
        if ($method !== 'GET') {
            $options['json'] = $payload;
        }
        try {
            $response = (new Client(['base_uri' => 'https://api.github.com']))->request($method, $path, $options);
        } catch (GuzzleException $e) {
            return ['status' => 0, 'body' => ['message' => $e->getMessage()]];
        }
        $body = json_decode((string) $response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
    }

    private static function env(string $key): string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return is_string($value) ? trim($value) : '';
    }
}
