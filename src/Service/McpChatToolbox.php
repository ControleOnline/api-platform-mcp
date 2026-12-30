<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Status;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use Doctrine\ORM\EntityManagerInterface;

/**
 * MCP client of the attendance AI: the tools exposed to the LLM per channel.
 *
 * RULE (app-community#1878): the AI accesses ONLY the MCP. Every new capability becomes an MCP tool (an
 * McpToolProviderInterface in the package that owns it) and reaches the AI through tools/list + tools/call below,
 * run as the user of the conversation, so the MCP applies his role. It is forbidden to give the AI direct access to
 * services, repositories, the database, HTTP clients or tokens (GitHub, Paperclip, Jira, n8n...). The conversation
 * tools (classify_task, handoff_to_human, resolve_ticket, register_contact, requests, knowledge) are MCP tools too
 * (McpConversationTools, api-platform-mcp#195): listed and called through the MCP while this client keeps the
 * conversation open (McpConversationScope); this class only holds their rules (conversationDefinitions /
 * runConversationTool), never call them directly from the LLM loop.
 *
 *
 * - web (internal /ai chat of an employee): read-only MCP business tools, run as that employee.
 * - both channels, knowledge base (app-community#1805): knowledge_search / knowledge_get over the documentation sources
 *   the company configured (MediaWiki, WordPress), so the AI answers from the articles and sends their links.
 * - customer (conversation with a customer over WhatsApp, e-mail or /ai): classify_task keeps the
 *   CRM/support ticket right; handoff_to_human turns the conversation into relationship (sales/CRM)
 *   or support and removes the AI; register_contact pre-registers an unknown contact. Business data
 *   only through the read-only /mcp tools of McpChatContact::DATA_TOOLS, run as the contact's own
 *   user on a verified channel (app-community#1768).
 */
class McpChatToolbox
{
    public const CHANNEL_WEB = 'web';
    public const CHANNEL_CUSTOMER = 'customer';
    /** The AI closes the request when its answer solved it (app-community#1813). */
    public const RESOLVE_TOOL = 'resolve_ticket';
    /** Requests the AI may close: its own and support ones (CRM deals end through their stages). */
    public const RESOLVABLE_TYPES = ['ia', 'support'];
    public const HANDOFF_TYPES = ['relationship', 'support'];

    /** Mutating MCP tools are never offered to the chat. Marketing mutations are
     *  the exception: they are surfaced here because the MKT chat is the whole
     *  point of #100 — the UI enforces confirmation before sending force=true. */
    private const BLOCKED_TOOLS = [
        'write_business_data', 'linkedin_create_post', 'linkedin_create_organization_post', 'mercadolivre_import_products',
        // Amazon writes (stock, price, order import) stay on the authenticated /mcp endpoint only (#1209).
        'amazon_import_orders', 'amazon_update_listing_quantity', 'amazon_update_listing_price', 'amazon_sync_stock',
        // Shopee writes (stock, price, item, order import) stay on the authenticated /mcp endpoint only (#1208).
        'shopee_import_orders', 'shopee_update_stock', 'shopee_update_price', 'shopee_update_item', 'shopee_sync_stock',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly McpServerService $mcpServer,
        private readonly StatusService $statusService,
        private readonly ?McpChatTickets $tickets = null,
        private readonly ?\ControleOnline\Service\TicketRulesService $ticketRules = null,
        private readonly ?McpChatContact $contact = null,
        private readonly ?McpChatRequestTools $requestTools = null,
        private readonly ?McpKnowledgeBase $knowledge = null,
        private readonly ?McpConversationScope $scope = null,
    ) {
    }

    /** Conversation tools (McpConversationTools) of this channel / task. */
    private const CONVERSATION_TOOLS = [
        'handoff_to_human', 'classify_task', self::RESOLVE_TOOL, McpChatContact::REGISTER_TOOL,
        ...McpChatRequestTools::NAMES, ...McpKnowledgeBase::NAMES,
    ];

    /**
     * Tools offered to the LLM: all of them come from the MCP (tools/list), the conversation ones while this
     * client keeps the conversation open.
     *
     * @return list<array{name: string, description: string, schema: array<string, mixed>}>
     */
    public function definitions(string $channel, ?Task $task = null): array
    {
        $conversation = array_column($this->conversationDefinitions($channel, $task), 'name');
        $listed = $task !== null && $conversation !== [] ? $this->conversationMcpTools($channel, $task, $conversation) : [];

        if ($channel === self::CHANNEL_CUSTOMER) {
            $tools = $listed;
            if ($this->contact !== null && $task !== null) {
                // Super admin: every MCP tool his role allows (clients, tickets, GitHub, Paperclip...: app-community#1878);
                // other identified contacts: the read-only data tools. Always through the MCP, as the contact's own user.
                if ($this->contact->superAdmin($task) !== null) {
                    array_push($tools, ...$this->mcpTools(null, $conversation));
                } elseif ($this->contact->dataUser($task) !== null) {
                    array_push($tools, ...$this->mcpTools(McpChatContact::DATA_TOOLS));
                }
            }

            return $tools;
        }

        $tools = $this->mcpTools(null, $conversation);
        $byName = array_column($listed, null, 'name');
        // Knowledge first, the escalation last (same order as before the move to the MCP).
        foreach (McpKnowledgeBase::NAMES as $name) {
            if (isset($byName[$name])) {
                $tools[] = $byName[$name];
            }
        }
        if (isset($byName['handoff_to_human'])) {
            $tools[] = $byName['handoff_to_human'];
        }

        return $tools;
    }

    /**
     * Rules of the conversation tools served by McpConversationTools: which ones this conversation has.
     *
     * @return list<array{name: string, description: string, schema: array<string, mixed>}>
     */
    public function conversationDefinitions(string $channel, ?Task $task = null): array
    {
        if ($channel === self::CHANNEL_CUSTOMER) {
            // The super admin talks to the AI itself: no handoff to humans (app-community#1789).
            $superAdmin = $this->contact !== null && $task !== null && $this->contact->superAdmin($task) !== null;
            $tools = $superAdmin ? [$this->classifyDefinition($task)] : [$this->handoffDefinition($task), $this->classifyDefinition($task)];
            if ($task !== null && in_array($task->getType(), self::RESOLVABLE_TYPES, true)) {
                $tools[] = $this->resolveDefinition();
            }
            // One request per subject: look for existing ones and open/reopen separate ones (app-community#1797).
            if ($this->requestTools !== null && $task !== null && $task->getClient() !== null) {
                array_push($tools, ...$this->requestTools->definitions());
            }
            if ($this->knowledgeCompany($task) !== null) {
                array_push($tools, ...McpKnowledgeBase::definitions());
            }
            // Pre-registration only for contacts still being identified: never on an identified contact
            // nor on the super admin, whose messages may quote third parties (app-community#1797).
            if ($this->contact !== null && $task !== null && !$superAdmin && !McpChatAppIdentity::isApp($task)
                && ($this->contact->profile($task)['status'] ?? 'unknown') !== 'identified') {
                $tools[] = $this->registerDefinition();
            }

            return $tools;
        }

        $tools = [];
        if ($this->knowledge?->hasSources($task?->getProvider()) === true) {
            array_push($tools, ...McpKnowledgeBase::definitions());
        }
        if ($this->tickets !== null) {
            $tools[] = $this->escalateDefinition();
        }

        return $tools;
    }

    /**
     * The conversation tools as the MCP lists them, in the order of conversationDefinitions.
     *
     * @param list<string> $names
     * @return list<array{name: string, description: string, schema: array<string, mixed>}>
     */
    private function conversationMcpTools(string $channel, Task $task, array $names): array
    {
        if ($this->scope === null) {
            return [];
        }
        $listed = array_column(
            $this->scope->within($channel, $task, $this->companyOf($task), fn () => $this->mcpTools($names)),
            null,
            'name',
        );
        $tools = [];
        foreach ($names as $name) {
            if (isset($listed[$name])) {
                $tools[] = $listed[$name];
            }
        }

        return $tools;
    }

    private function companyOf(Task $task): People
    {
        $provider = $task->getProvider();

        return $provider instanceof People ? $provider : new People();
    }

    /**
     * @param list<string>|null $only allow-list (customer channel); null = every non-blocked tool
     * @return list<array{name: string, description: string, schema: array<string, mixed>}>
     */
    private function mcpTools(?array $only = null, array $except = []): array
    {
        $listed = $this->mcpServer->handle(['jsonrpc' => '2.0', 'id' => 'tools', 'method' => 'tools/list']);
        $tools = [];
        foreach ((array) ($listed['result']['tools'] ?? []) as $tool) {
            $name = (string) ($tool['name'] ?? '');
            if ($name === '' || in_array($name, self::BLOCKED_TOOLS, true) || in_array($name, $except, true)
                || self::mutating($tool) || ($only !== null && !in_array($name, $only, true))) {
                continue;
            }
            $schema = is_array($tool['inputSchema'] ?? null)
                ? $tool['inputSchema']
                : ['type' => 'object', 'properties' => new \stdClass()];
            // The conversation is filled by this client (executor), never chosen by the model.
            if (is_array($schema['properties'] ?? null)) {
                unset($schema['properties'][McpChatAdminTools::CONVERSATION_ARG]);
            }
            $tools[] = [
                'name' => $name,
                'description' => (string) ($tool['description'] ?? $name),
                'schema' => $schema,
            ];
        }

        return $tools;
    }

    /**
     * A tool that declares itself as not read-only (MCP annotation readOnlyHint: false, e.g. the api_* mutations
     * of api-community#549) is never offered to nor run by the chat: a prompt injection must not become a mutation
     * of API data (including printing shipping labels). Those tools stay on the authenticated /mcp endpoint only.
     *
     * @param array<string, mixed> $tool
     */
    private static function mutating(array $tool): bool
    {
        return is_array($tool['annotations'] ?? null) && ($tool['annotations']['readOnlyHint'] ?? null) === false;
    }

    /** @return list<string> names of the mutating tools the MCP lists now */
    private function mutatingTools(): array
    {
        $listed = $this->mcpServer->handle(['jsonrpc' => '2.0', 'id' => 'tools', 'method' => 'tools/list']);
        $names = [];
        foreach ((array) ($listed['result']['tools'] ?? []) as $tool) {
            if (is_array($tool) && self::mutating($tool)) {
                $names[] = (string) ($tool['name'] ?? '');
            }
        }

        return $names;
    }

    /** @return callable(string, array<string, mixed>): string */
    public function executor(string $channel, Task $task, People $company): callable
    {
        return function (string $name, array $args) use ($channel, $task, $company): string {
            // Conversation tools: through the MCP, with this conversation open (api-platform-mcp#195).
            if (in_array($name, self::CONVERSATION_TOOLS, true)) {
                if ($channel === self::CHANNEL_CUSTOMER && $name === 'handoff_to_human' && $this->contact?->superAdmin($task) !== null) {
                    return 'NOT DONE: you are talking to the super admin; keep the conversation with him (no handoff).';
                }
                if ($this->scope === null
                    || !in_array($name, array_column($this->conversationDefinitions($channel, $task), 'name'), true)) {
                    throw new \InvalidArgumentException("Tool not available: {$name}");
                }

                return $this->scope->within($channel, $task, $company, fn () => $this->callMcp(
                    $name,
                    [McpChatAdminTools::CONVERSATION_ARG => (int) $task->getId()] + $args,
                ));
            }
            if ($channel === self::CHANNEL_CUSTOMER) {
                return match (true) {
                    // Re-checked on every call: the user the service runs the tools as must still be the contact's.
                    in_array($name, McpChatContact::DATA_TOOLS, true) && $this->contact?->dataUser($task) !== null
                        => $this->customerData($task, $name, $args),
                    // Super admin: any tool the MCP lists for him; the MCP checks his role again on the call.
                    $this->contact?->superAdmin($task) !== null && in_array($name, array_column($this->mcpTools(), 'name'), true)
                        => $this->callMcp($name, $name === McpChatAdminTools::CREATE_TICKET && $task->getId()
                            ? [McpChatAdminTools::CONVERSATION_ARG => (int) $task->getId()] + $args : $args),
                    default => throw new \InvalidArgumentException("Tool not available: {$name}"),
                };
            }
            if (in_array($name, self::BLOCKED_TOOLS, true) || in_array($name, $this->mutatingTools(), true)) {
                throw new \InvalidArgumentException("Tool not available in chat: {$name}");
            }

            return $this->callMcp($name, $args);
        };
    }

    /**
     * Runs a conversation tool for McpConversationTools (called by the MCP server, never by the LLM loop).
     *
     * @param array<string, mixed> $args
     */
    public function runConversationTool(string $channel, string $name, array $args, Task $task, People $company): string
    {
        if (!in_array($name, array_column($this->conversationDefinitions($channel, $task), 'name'), true)) {
            throw new \InvalidArgumentException("Tool not available: {$name}");
        }
        if ($channel === self::CHANNEL_CUSTOMER) {
            return match (true) {
                $name === 'handoff_to_human' => $this->handoff($task, $company, $args),
                $name === 'classify_task' => $this->classify($task, $args),
                $name === self::RESOLVE_TOOL => $this->resolve($task, $company, $args),
                in_array($name, McpKnowledgeBase::NAMES, true) && ($owner = $this->knowledgeCompany($task)) !== null
                    => $this->knowledge->execute($owner, $name, $args),
                in_array($name, McpChatRequestTools::NAMES, true) && $this->requestTools !== null
                    => $this->requestTools->execute($name, $args, $task, $company),
                $name === McpChatContact::REGISTER_TOOL && $this->contact !== null => $this->registerContact($task, $company, $args),
                default => throw new \InvalidArgumentException("Tool not available: {$name}"),
            };
        }
        if (in_array($name, McpKnowledgeBase::NAMES, true) && $this->knowledge?->hasSources($company) === true) {
            return $this->knowledge->execute($company, $name, $args);
        }
        if ($name === 'handoff_to_human' && $this->tickets !== null) {
            return $this->tickets->escalate($task, $company, (string) ($args['type'] ?? ''), (string) ($args['summary'] ?? ''));
        }

        throw new \InvalidArgumentException("Tool not available: {$name}");
    }

    /** Company whose knowledge base the customer conversation uses (the provider of the request), if it has sources. */
    public function knowledgeCompany(?Task $task): ?People
    {
        $provider = $task?->getProvider();

        return $this->knowledge?->hasSources($provider) === true ? $provider : null;
    }

    /**
     * Hands the conversation to humans: ia -> relationship|support; the AI is unassigned.
     * Used by the AI tool and when an employee takes over.
     */
    /** @param ?People $takenBy the employee who took it over; null when the AI hands it to the team */
    public function handoff(Task $task, People $company, array $args, ?People $takenBy = null): string
    {
        $type = strtolower(trim((string) ($args['type'] ?? '')));
        if ($type === '' && in_array($task->getType(), self::HANDOFF_TYPES, true)) {
            $type = (string) $task->getType();
        }
        if (!in_array($type, self::HANDOFF_TYPES, true)) {
            throw new \InvalidArgumentException('type must be relationship or support');
        }
        if ($task->getType() !== $type) {
            $task->setType($type);
            $task->setTaskStatus($this->statusService->discoveryStatus('open', 'open', $type));
        }
        if (method_exists($task, 'setAiAgent')) {
            $task->setAiAgent(null);
        }
        // Weekly AI review (app-community#1818): the conversation went to a person at least once.
        if (method_exists($task, 'markHumanHandoff')) {
            $task->markHumanHandoff();
        }
        // Who takes it over is the responsible (an opportunity that already has a salesman keeps them).
        if ($takenBy && (!$task->getTaskFor() || $type !== 'relationship')
            && $this->ticketRules?->isResponder($company, $type, $takenBy)) {
            $task->setTaskFor($takenBy);
        }
        // AI first: the request had no responsible person while the AI attended; now the rule picks one.
        if (!$task->getTaskFor() && $this->ticketRules) {
            $responsible = $this->ticketRules->pickResponsible($task);
            if ($responsible) {
                $task->setTaskFor($responsible);
            }
        }
        $this->touch($task);
        $label = $type === 'support' ? 'Suporte' : 'Comercial';
        $this->note($task, $company, "[IA → {$label}] " . trim((string) ($args['summary'] ?? '')));

        return "OK: conversation is now with the {$label} team. Tell the customer, briefly, that a person will continue here.";
    }

    /** Pre-registration of the contact: own data saved, everything else in a private note for the team. */
    private function registerContact(Task $task, People $company, array $args): string
    {
        $result = $this->contact->register($task, $args);
        if ($result['notes'] !== []) {
            $this->note($task, $company, '[Pré-cadastro] ' . implode(' | ', $result['notes']));
        }

        return 'OK: ' . ($result['saved'] !== [] ? 'saved ' . implode(', ', $result['saved']) : 'nothing new saved on the contact')
            . '; the team was notified to validate the company. Do not promise access to company data.';
    }

    private function customerData(Task $task, string $name, array $args): string
    {
        if ($name === 'query_business_data' && McpChatAppIdentity::isApp($task)) {
            $ids = array_column($this->contact->profile($task)['companies'] ?? [], 'id');
            $choice = $this->contact->selectedCompany();
            if (count($ids) > 1 && $choice === null) {
                return McpChatCompanyChoice::QUESTION;
            }
            $choice ??= $ids[0] ?? null;
            $args['company_id'] ??= $choice;
            if ($args['company_id'] !== $choice || !in_array($choice, $ids, true)) {
                throw new \InvalidArgumentException('Company not available to this requester');
            }
            if (array_diff(array_keys($args), ['dataset', 'company_id', 'from', 'to', 'company_role',
                'record_id', 'aggregate', 'group_by', 'limit', 'offset'])) {
                return 'Filtro indisponível. Não use totais sem o filtro solicitado.';
            }
        }

        return $this->callMcp($name, $args);
    }

    /**
     * Closes the request: the answer solved it. A new message of the customer within the reopen window
     * (ticket-reopen-days) brings it back (api-platform-tasks).
     */
    private function resolve(Task $task, People $company, array $args): string
    {
        $task->setTaskStatus($this->statusService->discoveryStatus('closed', 'closed', (string) $task->getType()));
        $this->touch($task);
        $this->em->flush();
        $this->note($task, $company, '[IA → encerrado] ' . trim((string) ($args['reason'] ?? '')));

        return 'OK: request closed. Send your answer to the customer as usual; if he writes again, the request is reopened.';
    }

    private function resolveDefinition(): array
    {
        return [
            'name' => self::RESOLVE_TOOL,
            'description' => 'Close this request (api-platform-mcp#214). You MUST call it, before your final answer, when '
                . 'the customer clearly confirms it is solved, fixed, closed or that he needs nothing else (reason: his '
                . 'confirmation), and also when your answer solved what he asked (for example you sent the help article '
                . 'or the link of the task opened for it). Never close without a clear confirmation or a solved answer, '
                . 'never while you still wait for information from the customer or when a person must act; when in doubt, '
                . 'ask if it is solved. Do not use classify_task to close an ia/support request. Send your final answer '
                . 'normally; if he writes again on the same subject, this same request is reopened.',
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'reason' => ['type' => 'string', 'description' => 'What solved it (e.g. the article or task link sent).'],
                ],
                'required' => ['reason'],
                'additionalProperties' => false,
            ],
        ];
    }

    private function classify(Task $task, array $args): string
    {
        $changes = [];
        $statusName = trim((string) ($args['status'] ?? ''));
        if ($statusName !== '') {
            $status = $this->em->getRepository(Status::class)->findOneBy(['context' => $task->getType(), 'status' => $statusName]);
            if (!$status instanceof Status) {
                throw new \InvalidArgumentException('Unknown status for ' . $task->getType() . ': ' . $statusName);
            }
            $task->setTaskStatus($status);
            $changes[] = "status={$statusName}";
        }
        $title = trim((string) ($args['title'] ?? ''));
        if ($title !== '') {
            $task->setName(mb_substr($title, 0, 50));
            $changes[] = 'title';
        }
        if ($changes === []) {
            return 'Nothing to change.';
        }
        $this->touch($task);
        $this->em->flush();

        return 'OK: ' . implode(', ', $changes);
    }

    private function callMcp(string $name, array $args): string
    {
        $response = $this->mcpServer->handle([
            'jsonrpc' => '2.0',
            'id' => 'call',
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $args === [] ? new \stdClass() : $args],
        ]);
        if (isset($response['error'])) {
            throw new \RuntimeException((string) ($response['error']['message'] ?? 'MCP tool error'));
        }
        $texts = [];
        foreach ((array) ($response['result']['content'] ?? []) as $part) {
            $texts[] = (string) ($part['text'] ?? '');
        }

        // Keep tool output bounded so long datasets do not blow the context window.
        return mb_substr(implode("\n", $texts), 0, 20000);
    }

    /** Private note for employees; never sent to the customer. */
    public function note(Task $task, People $by, string $body): void
    {
        $note = new TaskInteration();
        $note->setTask($task);
        $note->setRegisteredBy($by);
        $note->setType('comment');
        $note->setVisibility('private');
        $note->setBody($body);
        $note->setStatus('done');
        $note->setRead(0);
        $note->setNotified(0);
        $this->em->persist($note);
        $this->em->flush();
    }

    private function touch(Task $task): void
    {
        if (method_exists($task, 'setAlterDate')) {
            $task->setAlterDate(new \DateTime('now'));
        }
    }

    /** @return list<string> */
    private function statusNames(?Task $task): array
    {
        if (!$task || $task->getType() === 'ia') {
            return [];
        }
        $names = [];
        foreach ($this->em->getRepository(Status::class)->findBy(['context' => $task->getType()]) as $status) {
            $names[] = (string) $status->getStatus();
        }

        return array_values(array_unique($names));
    }

    /** "novo = open, proposta = pending, ganho = closed": tells the AI which stage ends the request. */
    private function stageMeaning(?Task $task): string
    {
        if (!$task || $task->getType() === 'ia') {
            return '';
        }
        $parts = [];
        foreach ($this->em->getRepository(Status::class)->findBy(['context' => $task->getType()]) as $status) {
            $parts[(string) $status->getStatus()] = $status->getStatus() . ' = ' . $status->getRealStatus();
        }

        return $parts === [] ? '' : 'Stages: ' . implode(', ', $parts) . '.';
    }

    private function classifyDefinition(?Task $task): array
    {
        $statuses = $this->statusNames($task);
        $properties = ['title' => ['type' => 'string', 'description' => 'Short title for the ticket (max 50 chars).']];
        if ($statuses !== []) {
            $properties['status'] = ['type' => 'string', 'enum' => $statuses, 'description' => 'Current stage of this ticket. '
                . $this->stageMeaning($task) . ' When the subject is resolved (the customer confirms or has nothing else), move it to a closed stage.'];
        }

        return [
            'name' => 'classify_task',
            'description' => 'Keep the ticket classified as the conversation evolves: a clear title and, for '
                . 'CRM/support tickets, the stage that matches what has happened so far. Closing an ia/support '
                . 'request is resolve_ticket, not a stage change here (relationship closes by stage).',
            'schema' => ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false],
        ];
    }

    /** /ai: the company's AI could not solve it -> support or sales ticket with the platform team. */
    private function escalateDefinition(): array
    {
        return [
            'name' => 'handoff_to_human',
            'description' => 'Open a ticket with the platform team when you cannot solve the request with the data and tools '
                . 'you have, or when the user asks for a person. Use "support" for problems, errors, access and how-to that '
                . 'you could not resolve; use "relationship" for commercial matters (plans, prices, contracts, new features). '
                . 'The conversation so far goes with the ticket.',
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => self::HANDOFF_TYPES],
                    'summary' => ['type' => 'string', 'description' => 'What the user needs and what you already tried.'],
                ],
                'required' => ['type', 'summary'],
                'additionalProperties' => false,
            ],
        ];
    }

    private function registerDefinition(): array
    {
        return [
            'name' => McpChatContact::REGISTER_TOOL,
            'description' => 'Pre-registration of a contact that is not identified: saves what the contact told you '
                . '(partial data is fine; call again to complete). It never grants access to company data.',
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => 'Full name of the contact.'],
                    'email' => ['type' => 'string', 'description' => 'E-mail of the contact.'],
                    'company' => ['type' => 'string', 'description' => 'Name of the company the contact works for.'],
                    'document' => ['type' => 'string', 'description' => 'CNPJ of the company or CPF of the contact (digits).'],
                ],
                'additionalProperties' => false,
            ],
        ];
    }

    private function handoffDefinition(?Task $task): array
    {
        $needsType = !$task || $task->getType() === 'ia';

        return [
            'name' => 'handoff_to_human',
            'description' => 'Hand this conversation to a person and stop answering. '
                . ($needsType ? 'Use type "relationship" for sales (quotes, prices, buying, plans) and "support" for '
                    . 'help with the product, access or billing of existing customers. ' : '')
                . 'Call it when the matter needs a human or the customer asks for one, after collecting what '
                . 'the person needs (name, company, details of the request).',
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => self::HANDOFF_TYPES],
                    'summary' => ['type' => 'string', 'description' => 'Everything collected so far, for the employee.'],
                ],
                'required' => $needsType ? ['type', 'summary'] : ['summary'],
                'additionalProperties' => false,
            ],
        ];
    }
}
