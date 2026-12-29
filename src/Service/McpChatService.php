<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\File;
use ControleOnline\Entity\Integration;
use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleDomain;
use ControleOnline\Entity\Status;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * AI conversations persisted as Task + TaskInteration, processed by the McpChat queue.
 *
 * - Internal chat (/ai, employee): Task ia with announce {"channel":"mcp"}; MCP business tools run
 *   as that employee; replies are private and pushed only to the asking device.
 * - Customer conversation (WhatsApp or e-mail): while tasks.ai_agent is set
 *   the AI answers the customer (public reply -> TaskInterationService::notifyClient delivers it),
 *   classifies the ticket and hands off to relationship (CRM) or support. Employees answer the
 *   customer themselves in CRM/Support; an employee reply takes the conversation from the AI.
 * - assign(): an employee puts the AI on a CRM/support ticket; the AI makes the first contact.
 *
 * RULE (app-community#1878): the AI accesses ONLY the MCP, nothing inside the system. Its tools come from its MCP
 * client (McpChatToolbox), run as the user of the conversation. Every new capability becomes an MCP tool; it is
 * forbidden to give the AI direct access to services, repositories, the database, HTTP clients or tokens.
 */
class McpChatService
{
    public const CONFIG_KEY = McpChatProviderConfig::CONFIG_KEY;
    private const HISTORY_LIMIT = 30;
    /** Retries of the integration queue while the AI is unavailable (IntegrationService::MAX_RETRIES, delay 1, 2, 3 min). */
    public const PROVIDER_RETRIES = 3;
    /** Sent once to the customer while the AI is unavailable; ignored by the burst rule (api-platform-mcp#189). */
    public const HOLD_MESSAGE = 'Recebemos sua mensagem e já vamos responder. Só um instante, por favor.';
    /** Sent when every retry failed: a person of the team answers. */
    public const GAVE_UP_MESSAGE = 'Ainda não consegui responder por aqui. Uma pessoa da nossa equipe vai te responder em breve.';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly McpChatProviderConfig $providers,
        private readonly McpChatLlmClient $llm,
        private readonly McpChatToolbox $toolbox,
        private readonly McpChatPrompts $prompts,
        private readonly McpChatTickets $tickets,
        private readonly ?McpChatQueue $queue = null,
        private readonly ?McpCompanyScopeProviderInterface $companyScopeProvider = null,
        private readonly ?ConversationRealtimeNotifier $realtime = null,
        private readonly ?TokenStorageInterface $tokenStorage = null,
        private readonly ?RequestStack $requestStack = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\ControleOnline\Service\TicketAttendanceService $attendance = null,
        private readonly ?McpChatContact $contact = null,
        private readonly ?McpChatInstructions $instructions = null,
        private readonly ?McpKnowledgeBase $knowledge = null,
        private readonly ?McpChatVoice $voice = null,
        private readonly ?McpChatAppIdentity $appIdentity = null,
    ) {
    }

    /**
     * Requests (support / relationship) are answered by the AI person of that kind of request (a named
     * employee of the company with a bot user), so the conversation shows who spoke. Other chats: the company.
     */
    private function aiAuthor(Task $task, People $company): People
    {
        $provider = $task->getProvider();
        if ($this->attendance && $provider instanceof People && in_array($task->getType(), ['support', 'relationship'], true)) {
            return $this->attendance->aiPeople($provider, (string) $task->getType());
        }

        return $company;
    }

    /** The welcome message of the kind of request, once, before the AI's first answer. */
    private function welcome(Task $task, People $author): void
    {
        $provider = $task->getProvider();
        $text = $provider instanceof People && $this->attendance ? $this->attendance->welcome($provider, (string) $task->getType()) : null;
        if ($text === null || $author === $provider) {
            return;
        }
        $already = $this->em->getRepository(TaskInteration::class)->count(['task' => $task, 'registeredBy' => $author]);
        if ($already === 0) {
            $this->addInteraction($task, $author, $text, 'public', 'done');
            $this->em->flush();
        }
    }

    /**
     * POST /mcp/chat — internal chat of an employee of the company, with that company's AI.
     * Customers never use /ai: they reach the company AI through its WhatsApp / e-mail connections.
     *
     * @param array{provider?: string, task_id?: int, message: string, company_id?: int} $input
     * @return array<string, mixed>
     */
    public function chat(array $input): array
    {
        $message = trim((string) ($input['message'] ?? ''));
        $user = $this->currentPeople();
        // /ai belongs to the company's employees and uses that company's AI; outsiders get a 400.
        $company = $this->resolveCompany(isset($input['company_id']) ? (int) $input['company_id'] : null);
        $file = $this->attachment($input['file_id'] ?? null, $user, $company);
        if ($message === '' && $file !== null) {
            // The model only reads text: it learns that something was attached.
            // Plain text: task_interations.body is not utf8mb4 (no emoji).
            $message = 'Anexo: ' . $file->getFileName();
        }
        if ($message === '') {
            throw new \InvalidArgumentException('message is required');
        }
        $taskId = isset($input['task_id']) ? (int) $input['task_id'] : 0;

        // A ticket the user opened with the platform, or a company without its own AI: ticket mode.
        $ticket = $taskId ? $this->tickets->findOwn($taskId, $user) : null;
        // The requests screen (app-community#1592) always opens human requests: relationship or support.
        // The internal AI chat stays only for callers that send no type (API compatibility).
        $requestType = in_array($input['type'] ?? null, McpChatTickets::TYPES, true) ? (string) $input['type'] : null;
        $resolved = $ticket || $requestType ? null : $this->providers->resolve($company, $input['provider'] ?? null);
        if ($ticket || $resolved === null) {
            // Opening the request and saving its first message are one unit: a refused message must not
            // leave an empty request behind.
            $connection = $this->em->getConnection();
            $connection->beginTransaction();
            try {
                $result = $this->ticketMessage($ticket, $user, $company, (string) ($input['type'] ?? 'support'), $message, $file);
                $connection->commit();

                return $result;
            } catch (\Throwable $e) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                throw $e;
            }
        }
        [$provider, $config] = $resolved;

        $task = $taskId
            ? $this->ownInternalChat($taskId, $user, $company)
            : $this->newInternalChat($user, $company, $provider, (string) $config['model'], $message);
        $channel = McpChatToolbox::CHANNEL_WEB;
        $visibility = 'private';

        $interaction = $this->addInteraction($task, $user, $message, $visibility, 'pending');
        $interaction->setFile($file);
        $this->em->flush();
        $integrationId = $this->enqueue($task, $company, $channel, 'customer', $interaction->getId(), $provider);

        return [
            'task_id' => $task->getId(),
            'interaction_id' => $interaction->getId(),
            'integration_id' => $integrationId,
            'type' => $task->getType(),
            'provider' => $provider,
            'status' => 'pending',
            'message' => null,
            'async' => true,
        ];
    }

    /**
     * Message on a ticket to the platform (opened now if needed). Humans of the platform answer in
     * CRM / Support; if they put their AI on the ticket, it answers with the platform's tokens.
     *
     * @return array<string, mixed>
     */
    private function ticketMessage(?Task $ticket, People $user, People $company, string $type, string $message, ?File $file = null): array
    {
        $ticket ??= $this->tickets->open($user, $company, $type, $message);
        $platform = $ticket->getProvider();
        $withAi = (bool) $ticket->getAiAgent();
        $interaction = $this->addInteraction($ticket, $user, $message, 'public', $withAi ? 'pending' : 'done');
        $interaction->setFile($file);
        if (method_exists($ticket, 'setAlterDate')) {
            $ticket->setAlterDate(new \DateTime('now'));
        }
        $this->em->flush();

        if (McpChatAppIdentity::isApp($ticket) && $this->appIdentity !== null) {
            $this->appIdentity->stamp($interaction);
            $this->em->flush();
        }

        if ($withAi) {
            $this->enqueue($ticket, $platform, McpChatToolbox::CHANNEL_CUSTOMER, 'customer', $interaction->getId(), $ticket->getAiAgent());
        } else {
            $this->notify($platform, $ticket, null, ['event' => 'conversation_message', 'status' => 'received', 'interaction_id' => $interaction->getId()]);
        }

        return [
            'task_id' => $ticket->getId(),
            'interaction_id' => $interaction->getId(),
            'mode' => 'ticket',
            'type' => $ticket->getType(),
            'status' => $withAi ? 'pending' : 'done',
            'async' => $withAi,
        ];
    }

    /**
     * An employee puts the AI on a customer ticket (CRM/support/ia). Optional instructions are kept
     * as a private note; the AI then writes to the customer through the ticket's connection.
     *
     * @return array{task_id: int, ai_agent: string}
     */
    public function assign(int $taskId, ?string $instructions, ?string $provider = null, ?int $companyId = null): array
    {
        $company = $this->resolveCompany($companyId);
        $task = $this->customerTicket($taskId, $company);
        if ($this->providers->resolve($company, $provider) === null) {
            throw new \InvalidArgumentException('AI provider not configured or disabled for this company');
        }
        $task->setAiAgent($provider ?: 'auto');
        // The AI is the responsible now (Luiz Kim, 29/12): the attendant leaves and hears nothing until someone takes
        // it over. An opportunity keeps its salesman, who only sees his own in the CRM app.
        if ($task->getType() !== 'relationship') {
            $task->setTaskFor(null);
        }
        $this->tickets->addCustomerContacts($task);
        $instructions = trim((string) $instructions);
        $this->toolbox->note($task, $this->currentPeople(), '[Instruções para a IA] ' . ($instructions !== '' ? $instructions : 'Fazer o primeiro contato.'));
        $this->enqueue($task, $company, McpChatToolbox::CHANNEL_CUSTOMER, 'assign', 0, $task->getAiAgent());

        return ['task_id' => (int) $task->getId(), 'ai_agent' => (string) $task->getAiAgent()];
    }

    /**
     * An employee takes a ticket from the AI (optionally moving ia -> relationship|support) and becomes its
     * responsible, when they may answer that context.
     *
     * @return array{task_id: int, type: string}
     */
    public function humanHandoff(int $taskId, string $type, ?int $companyId = null): array
    {
        $company = $this->resolveCompany($companyId);
        $task = $this->customerTicket($taskId, $company);
        $this->toolbox->handoff($task, $company, [
            'type' => $type,
            'summary' => 'Assumido por ' . trim((string) $this->currentPeople()->getName()),
        ], $this->currentPeople());
        $this->notify($company, $task, null, ['status' => 'done', 'handoff' => $task->getType()]);

        return ['task_id' => (int) $task->getId(), 'type' => (string) $task->getType()];
    }

    /** Integration queue handler (queueName=McpChat). */
    public function integrate(Integration $integration): void
    {
        $data = json_decode((string) $integration->getBody(), true);
        if (!is_array($data)) {
            throw new \RuntimeException('Invalid McpChat integration body');
        }
        // The queue retries with a growing delay when the AI is unavailable (api-platform-mcp#189).
        $data['_retry'] = (int) $integration->getRetry();
        $this->processQueuedChat($data, $integration->getUser());
    }

    /**
     * In the worker there is no request: the job runs in the domain of the company whose AI answers,
     * so the main company (and so who can access which company) is that company's (app-community#1768).
     *
     * @param array<string, mixed> $data
     */
    public function processQueuedChat(array $data, ?User $asUser = null): void
    {
        $company = $this->resolveCompany(isset($data['company_id']) ? (int) $data['company_id'] : null, skipUserScope: true);
        $this->inCompanyDomain($company, fn () => $this->runQueuedChat($data, $asUser));
    }

    private function inCompanyDomain(People $company, callable $fn): mixed
    {
        if ($this->requestStack === null || $this->requestStack->getCurrentRequest() !== null) {
            return $fn();
        }
        $domain = $this->em->getRepository(PeopleDomain::class)->findOneBy(['people' => $company], ['id' => 'ASC']);
        if (!$domain instanceof PeopleDomain) {
            return $fn();
        }
        $request = Request::create('/mcp/chat/process', 'GET');
        $request->headers->set('app-domain', (string) $domain->getDomain());
        $this->requestStack->push($request);
        try {
            return $fn();
        } finally {
            $this->requestStack->pop();
        }
    }

    /** @param array<string, mixed> $data */
    private function runQueuedChat(array $data, ?User $asUser): void
    {
        $task = $this->em->getRepository(Task::class)->find((int) ($data['task_id'] ?? 0));
        if (!$task instanceof Task) {
            throw new \RuntimeException('task not found for McpChat job');
        }
        $channel = $this->isInternalChat($task) ? McpChatToolbox::CHANNEL_WEB : McpChatToolbox::CHANNEL_CUSTOMER;
        $device = trim((string) ($data['device'] ?? '')) ?: null;
        $interactionId = (int) ($data['interaction_id'] ?? 0);
        $company = $this->resolveCompany(isset($data['company_id']) ? (int) $data['company_id'] : null, skipUserScope: true);
        $platform = isset($data['platform_id']) ? $this->em->getRepository(People::class)->find((int) $data['platform_id']) : null;
        $this->tickets->usePlatform($platform instanceof People ? $platform : null);
        $userInteraction = $interactionId ? $this->em->getRepository(TaskInteration::class)->find($interactionId) : null;
        $userInteraction = $userInteraction instanceof TaskInteration ? $userInteraction : null;
        // From the customer's message to the answer, stage by stage (api-platform-mcp#206).
        $latency = new McpChatLatency(microtime(true), $userInteraction ? (float) $userInteraction->getCreatedAt()->getTimestamp() : null);

        // Customer conversations are answered only while an AI is assigned (a person may have taken over).
        if ($channel === McpChatToolbox::CHANNEL_CUSTOMER && !$task->getAiAgent()) {
            $this->setStatus($userInteraction, 'done');

            return;
        }

        // One answer per burst of customer messages (app-community#1797).
        if ($channel === McpChatToolbox::CHANNEL_CUSTOMER && $userInteraction !== null && !$this->burstAllowsAnswer($task, $userInteraction)) {
            $this->setStatus($userInteraction, 'done');

            return;
        }
        if ($channel === McpChatToolbox::CHANNEL_CUSTOMER && $userInteraction !== null) {
            $latency->mark('burst');
        }

        $toolsUsed = [];
        $usedProvider = null;
        $this->setStatus($userInteraction, 'processing');
        $this->notify($company, $task, $device, ['status' => 'processing', 'user_interaction_id' => $interactionId]);

        try {
            // Preparing the run (the AI person, the contact, the history) may fail too: inside the try, so the team
            // gets the internal note and the customer's message is marked as an error, never left pending (#1829).
            // The AI speaks as the AI person of this kind of request, named in the MANAGER (e.g. "Tião").
            $aiName = $channel === McpChatToolbox::CHANNEL_CUSTOMER ? (string) $this->aiAuthor($task, $company)->getName() : '';
            // /ai: the employee who asked. Customer: the contact's own login (only on a verified channel and
            // with company access), so the read-only /mcp tools see exactly what the contact sees logged in.
            $app = $channel === McpChatToolbox::CHANNEL_CUSTOMER && McpChatAppIdentity::isApp($task);
            $verified = null;
            $runAs = match (true) {
                $app => $this->appIdentity?->requester($task, $interactionId, ($data['trigger'] ?? '') === 'assign', $verified),
                $channel === McpChatToolbox::CHANNEL_WEB => $asUser,
                default => $this->contact?->dataUser($task),
            };
            // The AI people of the company speak as the assistant in the history, not as employees.
            $history = $this->recentInteractions($task);
            $assistantIds = [];
            $provider = $task->getProvider();
            foreach ($history as $row) {
                $by = $row->getRegisteredBy();
                if ($by instanceof People && $provider instanceof People && $this->attendance?->isAiPeople($provider, $by)) {
                    $assistantIds[] = (int) $by->getId();
                }
            }
            // Answer in audio when the company's AI voice asks for it (api-whisper#19).
            $speak = $channel === McpChatToolbox::CHANNEL_CUSTOMER && (bool) $this->voice?->wantsAudio($company, $userInteraction);
            $candidates = $this->providers->candidates($company, isset($data['provider']) ? (string) $data['provider'] : null);
            if ($candidates === []) {
                throw new \RuntimeException('AI provider not configured for this company');
            }

            $latency->mark('context');

            $answer = null;
            $choice = null;
            if ($verified !== null && $runAs !== null) {
                $companies = $this->appIdentity->roles()->getAccessibleCompaniesForPeople($runAs->getPeople());
                $body = (string) $verified->getBody();
                $choice = McpChatCompanyChoice::selected($body, $companies);
                if (count($companies) > 1 && $choice === null && McpChatCompanyChoice::needsChoice($body)) {
                    $answer = McpChatCompanyChoice::QUESTION;
                    $candidates = [];
                }
            }
            // Built here, not inside the arrow function below: fn() captures by value, and the log must see the tools used.
            $this->knowledge?->resetLinks();
            $executor = $this->keepingConnection($this->toolbox->executor($channel, $task, $company), $toolsUsed);
            foreach ($candidates as $i => [$provider, $config]) {
                try {
                    $usedProvider = $provider;
                    $answer = $this->asUser($runAs, fn () => $this->llm->run(
                        $provider,
                        $config,
                        $this->prompts->system(
                            $channel, (string) ($data['trigger'] ?? 'customer'), $company, $task,
                            trim((string) ($config['system_prompt'] ?? '')),
                            $channel === McpChatToolbox::CHANNEL_CUSTOMER ? (string) $this->contact?->prompt($task) : '',
                            $aiName
                        )
                            . ($speak ? $this->voice->prompt($company) : ''),
                        $this->prompts->history($history, $company, $task, $channel, $assistantIds),
                        $this->toolbox->definitions($channel, $task),
                        $executor,
                    ), $app ? $task : null, $choice);
                    break;
                } catch (McpChatProviderUnavailableException $e) {
                    // Next connected AI of the same company, only while no tool ran (tools may have side effects).
                    if ($toolsUsed !== [] || $i === count($candidates) - 1) {
                        throw $e;
                    }
                    $this->logger?->warning('McpChat provider unavailable, trying the next one: ' . $e->getMessage(), ['provider' => $provider]);
                    $this->ensureConnection();
                }
            }
            // The LLM can take longer than MySQL's wait_timeout (15 s on dev) with no query in between.
            $this->ensureConnection();
            $latency->mark('model');

            // Customer conversations: public, so notifyClient delivers it through the ticket's connection.
            // Customer conversations and /ai chats escalated to a ticket during this run are public.
            $visibility = $channel === McpChatToolbox::CHANNEL_CUSTOMER || !$this->isInternalChat($task) ? 'public' : 'private';
            $author = $channel === McpChatToolbox::CHANNEL_CUSTOMER ? $this->aiAuthor($task, $company) : $company;
            if ($channel === McpChatToolbox::CHANNEL_CUSTOMER) {
                $this->welcome($task, $author);
            }
            $text = McpChatPrompts::cleanAnswer((string) $answer);
            $text = $this->knowledge?->withLinks($text) ?? $text;
            // Spoken before the answer is saved: saving it sends it to the customer (with the audio, when there is one).
            $audio = $speak ? $this->voice->audio($company, $text) : null;
            if ($audio !== null) {
                // The synthesis may outlast MySQL's wait_timeout.
                $this->ensureConnection();
                $audio = $this->voice->store($company, $audio);
                $latency->mark('voice');
            }
            $assistant = $this->addInteraction($task, $author, $text, $visibility, 'done');
            if ($audio !== null) {
                $assistant->setFile($audio);
            }
            $this->setStatus($userInteraction, 'done', flush: false);
            if (method_exists($task, 'setAlterDate')) {
                $task->setAlterDate(new \DateTime('now'));
            }
            $this->em->flush();

            if ($channel === McpChatToolbox::CHANNEL_WEB && !$this->isInternalChat($task)) {
                // Escalated: the platform team sees the new ticket live in CRM / Support.
                $this->notify($task->getProvider(), $task, null, ['event' => 'conversation_message', 'status' => 'received']);
            }
            $this->notify($company, $task, $device, [
                'status' => 'done',
                'interaction_id' => $assistant->getId(),
                'user_interaction_id' => $interactionId,
                'handoff' => $task->getAiAgent() ? null : $task->getType(),
            ]);
            $latency->mark('send');
            $this->logLatency($latency, $task, $interactionId, $channel, 'done', $usedProvider, $toolsUsed);
        } catch (\Throwable $e) {
            $this->ensureConnection();
            $unavailable = $e instanceof McpChatProviderUnavailableException
                && $channel === McpChatToolbox::CHANNEL_CUSTOMER
                && $toolsUsed === [];
            $retry = isset($data['_retry']) ? (int) $data['_retry'] : null;
            if ($unavailable && $retry !== null && $retry < self::PROVIDER_RETRIES) {
                // The AI is down: the customer hears from us now and the queue tries again later.
                $this->holdCustomer($task, $company, $userInteraction, $retry);
                $this->logger?->warning('McpChat AI unavailable, retrying later: ' . $e->getMessage(), [
                    'task' => $task->getId(),
                    'interaction' => $interactionId,
                    'retry' => $retry,
                ]);
                $latency->mark('failed');
                $this->logLatency($latency, $task, $interactionId, $channel, 'retry', $usedProvider, $toolsUsed);
                throw new McpChatRetryLaterException('AI unavailable, retry ' . ($retry + 1) . ': ' . $e->getMessage(), 0, $e);
            }
            if ($unavailable) {
                $this->logger?->critical('McpChat customer left without an AI answer: ' . $e->getMessage(), [
                    'task' => $task->getId(),
                    'interaction' => $interactionId,
                    'company' => $company->getId(),
                ]);
            }
            $this->logger?->error('McpChat failed: ' . $e->getMessage(), [
                'task' => $task->getId(),
                'interaction' => $interactionId,
                'provider' => $data['provider'] ?? null,
                'company' => $company->getId(),
                'tools' => $toolsUsed,
            ]);
            $note = null;
            try {
                // Persisted so the failure is visible after a reload, not only in the WebSocket event.
                // /ai (internal chat): a short message to the user. Customer conversations: a private
                // note for the team only — the customer never sees errors.
                $note = $channel === McpChatToolbox::CHANNEL_WEB
                    ? $this->addInteraction($task, $company, 'Não consegui responder agora. Tente novamente em instantes.', 'private', 'error')
                    : $this->addInteraction($task, $company, '[Interno] Falha na resposta automática: ' . mb_substr($e->getMessage(), 0, 300), 'private', 'error');
                if ($unavailable) {
                    // Never silence: the customer knows a person will answer.
                    $this->addInteraction($task, $this->aiAuthor($task, $company), self::GAVE_UP_MESSAGE, 'public', 'done');
                }
                $this->setStatus($userInteraction, 'error', flush: false);
                $this->em->flush();
            } catch (\Throwable) {
                $note = null;
                // The ORM may be closed by the failure itself (a failed flush): record it with plain SQL.
                $this->recordFailure($task, $company, $userInteraction, $channel === McpChatToolbox::CHANNEL_WEB
                    ? 'Não consegui responder agora. Tente novamente em instantes.'
                    : '[Interno] Falha na resposta automática: ' . mb_substr($e->getMessage(), 0, 300));
            }
            if ($channel === McpChatToolbox::CHANNEL_CUSTOMER) {
                $this->giveToPerson($task, $company);
            }
            $this->notify($company, $task, $device, [
                'status' => 'error',
                'interaction_id' => $note?->getId(),
                'user_interaction_id' => $interactionId,
                'body' => mb_substr($e->getMessage(), 0, 300),
            ]);
            $latency->mark('failed');
            $this->logLatency($latency, $task, $interactionId, $channel, 'error', $usedProvider, $toolsUsed);
            // Not rethrown: a retry would call the LLM again and duplicate replies.
        }
    }

    /**
     * One log line per answer with the ms of each stage (api-platform-mcp#206): queue, burst, context, model,
     * voice, send (or failed). Slow answers are warnings so they stand out (api-community#518 p95 goal).
     *
     * @param list<string> $toolsUsed
     */
    private function logLatency(McpChatLatency $latency, Task $task, int $interactionId, string $channel, string $outcome, ?string $provider, array $toolsUsed): void
    {
        $context = [
            'task' => $task->getId(),
            'interaction' => $interactionId,
            'channel' => $channel,
            'outcome' => $outcome,
            'provider' => $provider,
            'tools' => count($toolsUsed),
        ] + $latency->context();
        if ($latency->isSlow()) {
            $this->logger?->warning('McpChat latency', $context);

            return;
        }
        $this->logger?->info('McpChat latency', $context);
    }

    /** First failed attempt: a short public message to the customer; the message stays pending for the retry. */
    private function holdCustomer(Task $task, People $company, ?TaskInteration $userInteraction, int $retry): void
    {
        try {
            if ($retry === 0) {
                $this->addInteraction($task, $this->aiAuthor($task, $company), self::HOLD_MESSAGE, 'public', 'done');
            }
            $this->setStatus($userInteraction, 'pending', flush: false);
            $this->em->flush();
        } catch (\Throwable $hold) {
            $this->logger?->error('McpChat hold message failed: ' . $hold->getMessage(), ['task' => $task->getId()]);
        }
    }

    /**
     * The AI could not answer for good: the request goes to a person (the salesman of an opportunity, else the
     * distribution rule), who is warned by the hand-over note. A contact still in triage has no team yet: it stays.
     */
    private function giveToPerson(Task $task, People $company): void
    {
        if (!$task->getAiAgent() || !in_array($task->getType(), ['support', 'relationship'], true)) {
            return;
        }
        try {
            $this->toolbox->handoff($task, $company, ['summary' => 'A IA não conseguiu responder ao cliente.']);
        } catch (\Throwable $e) {
            $this->logger?->error('McpChat could not give the request to a person: ' . $e->getMessage(), ['task' => $task->getId()]);
        }
    }

    /** Last resort when the ORM cannot write: the note for the team and the customer's message marked as an error. */
    private function recordFailure(Task $task, People $company, ?TaskInteration $userInteraction, string $body): void
    {
        try {
            $connection = $this->em->getConnection();
            $connection->insert('task_interations', [
                'task_id' => (int) $task->getId(),
                'registered_by_id' => (int) $company->getId(),
                'type' => 'comment',
                'visibility' => 'private',
                'status' => 'error',
                'body' => $body,
                'created_at' => date('Y-m-d H:i:s'),
                'is_read' => 0,
                'notified' => 0,
            ]);
            if ($userInteraction?->getId()) {
                $connection->update('task_interations', ['status' => 'error'], ['id' => (int) $userInteraction->getId()]);
            }
        } catch (\Throwable) {
            // Nothing else to do: the error is in the log.
        }
    }

    /** The company of a configuration request, within the user's scope. */
    public function companyFor(?int $companyId): People
    {
        return $this->resolveCompany($companyId);
    }

    /** @return array{default: string} */
    public function setDefaultProvider(string $provider, ?int $companyId = null): array
    {
        return $this->providers->setDefault($this->resolveCompany($companyId), $provider);
    }

    public function defaultProvider(?int $companyId = null): ?string
    {
        return $this->providers->resolve($this->resolveCompany($companyId), null)[0] ?? null;
    }

    /** @return list<array<string, mixed>> */
    public function listConfiguredProviders(?int $companyId = null): array
    {
        return $this->providers->listConfigured($this->resolveCompany($companyId));
    }

    /** @return array<string, mixed> */
    public function getProvidersConfigForUi(?int $companyId = null): array
    {
        $company = $this->resolveCompany($companyId);

        return $this->providers->forUi($company) + ['knowledge' => $this->knowledge?->forUi($company)];
    }

    /** Every instruction of the company's AI, with its default (agents configuration, app-community#1771). */
    public function getInstructionsForUi(?int $companyId = null): array
    {
        return ['instructions' => $this->requireInstructions()->forUi($this->resolveCompany($companyId))];
    }

    /** @param array<string, mixed> $texts key => text; empty or default text restores the default */
    public function saveInstructions(array $texts, ?int $companyId = null): array
    {
        return ['instructions' => $this->requireInstructions()->save($this->resolveCompany($companyId), $texts)];
    }

    private function requireInstructions(): McpChatInstructions
    {
        return $this->instructions ?? throw new \RuntimeException('AI instructions are not configured');
    }

    /**
     * Post types / categories of a knowledge source being configured (app-community#1805).
     *
     * @param array<string, mixed> $source
     * @return array{options: list<array{value: string, label: string}>}
     */
    public function knowledgeSourceOptions(array $source, ?int $companyId = null): array
    {
        $knowledge = $this->knowledge ?? throw new \RuntimeException('Knowledge base is not configured');

        return ['options' => $knowledge->options($this->resolveCompany($companyId), $source)];
    }

    /** @return array{config_id: int} */
    public function saveProvidersConfig(array $providers, ?int $companyId = null, ?array $knowledgeSources = null): array
    {
        $company = $this->resolveCompany($companyId);
        $saved = $providers !== [] ? $this->providers->save($company, $providers) : [];
        if ($knowledgeSources !== null) {
            $saved['knowledge_sources'] = ($this->knowledge ?? throw new \RuntimeException('Knowledge base is not configured'))
                ->save($company, $knowledgeSources);
        }

        return $saved;
    }

    public function isInternalChat(?Task $task): bool
    {
        $announce = $task?->getAnnounce(true) ?? [];

        return $task?->getType() === 'ia' && !array_is_list($announce) && ($announce['channel'] ?? '') === 'mcp';
    }

    private function enqueue(Task $task, People $company, string $channel, string $trigger, int $interactionId, ?string $provider): ?int
    {
        $auth = $this->security->getUser();
        $job = [
            'action' => 'mcp_chat',
            'channel' => $channel,
            'trigger' => $trigger,
            'task_id' => $task->getId(),
            'interaction_id' => $interactionId,
            'provider' => $provider !== 'auto' ? $provider : null,
            'company_id' => $company->getId(),
            'platform_id' => $this->tickets->platformId(),
            'device' => trim((string) $this->requestStack?->getCurrentRequest()?->headers->get('device', '')),
        ];
        if ($this->queue === null) {
            $this->processQueuedChat($job); // tests / no queue wired

            return null;
        }

        // Runs right after the response; the worker is only the fallback.
        return $this->queue->add($job, $company, $auth instanceof User ? $auth : null);
    }

    /** Run as the employee who asked so MCP tools apply that user's company scope. */
    private function asUser(?User $user, callable $fn, ?Task $appTask = null, ?int $choice = null): mixed
    {
        if (($user === null && $appTask === null) || $this->tokenStorage === null) {
            return $fn();
        }
        $previous = $this->tokenStorage->getToken();
        $token = $user === null ? null : new UsernamePasswordToken($user, 'mcp_chat', $user->getRoles());
        if ($appTask !== null) {
            $token?->setAttribute(McpChatAppIdentity::SCOPE, $appTask);
            $token?->setAttribute(McpChatCompanyChoice::ATTRIBUTE, $choice);
        }
        $this->tokenStorage->setToken($token);
        // After the response (kernel.terminate) or in the worker there is no request, and the MCP read
        // queries need one (they apply the API securityFilter through its query string).
        $pushed = false;
        if ($this->requestStack !== null && $this->requestStack->getCurrentRequest() === null) {
            $this->requestStack->push(Request::create('/mcp/chat/process', 'GET'));
            $pushed = true;
        }
        try {
            return $fn();
        } finally {
            if ($pushed) {
                $this->requestStack->pop();
            }
            $this->tokenStorage->setToken($previous);
        }
    }

    /** Internal chats: the asking device only. Customer conversations: company MANAGER devices (+ asking device). */
    private function notify(People $company, Task $task, ?string $device, array $event): void
    {
        $event += ['event' => 'mcp_chat_reply', 'channel' => $this->isInternalChat($task) ? 'web' : 'customer'];
        try {
            if ($this->isInternalChat($task)) {
                if ($device) {
                    $this->realtime?->notify($company, $task, $event, $device);
                }
                return;
            }
            $this->realtime?->notify($company, $task, $event);
            if ($device) {
                $this->realtime?->notify($company, $task, $event, $device);
            }
        } catch (\Throwable) {
            // Realtime is best effort; the front reloads on its own fallback timer.
        }
    }

    /** @return list<TaskInteration> oldest first */
    /**
     * Waits while the customer is still sending (or an audio is being transcribed) and tells whether this
     * job answers the burst: false when a newer customer message or an answer after it already exists.
     */
    private function burstAllowsAnswer(Task $task, TaskInteration $trigger): bool
    {
        $provider = $task->getProvider();
        $clientId = (int) $task->getClient()?->getId();
        for ($guard = 0; $guard < 20; $guard++) {
            $rows = [];
            $assistantIds = $provider instanceof People ? [(int) $provider->getId()] : [];
            foreach ($this->em->getConnection()->fetchAllAssociative(
                'SELECT ti.id, ti.registered_by_id, ti.visibility, ti.body, ti.created_at, f.file_type '
                . 'FROM task_interations ti LEFT JOIN files f ON f.id = ti.file_id '
                . "WHERE ti.task_id = ? AND ti.type = 'comment' ORDER BY ti.id DESC LIMIT 30",
                [(int) $task->getId()],
            ) as $r) {
                $author = (int) $r['registered_by_id'];
                if ($author !== $clientId && $provider instanceof People && !in_array($author, $assistantIds, true)) {
                    $by = $this->em->getRepository(People::class)->find($author);
                    if ($by instanceof People && $this->attendance?->isAiPeople($provider, $by)) {
                        $assistantIds[] = $author;
                    }
                }
                if (trim((string) $r['body']) === self::HOLD_MESSAGE) {
                    continue;
                }
                $rows[] = [
                    'id' => (int) $r['id'],
                    'author' => $author,
                    'public' => $r['visibility'] === 'public',
                    'audio' => $r['file_type'] === 'audio',
                    'body' => (string) $r['body'],
                    'at' => strtotime((string) $r['created_at']) ?: time(),
                ];
            }
            $decision = McpChatBurst::decide(array_reverse($rows), (int) $trigger->getId(), $clientId, $assistantIds, time());
            if (!is_int($decision)) {
                return $decision === McpChatBurst::ANSWER;
            }
            sleep(max(1, $decision));
            $this->ensureConnection();
        }

        return true;
    }

    private function recentInteractions(Task $task): array
    {
        $rows = $this->em->getRepository(TaskInteration::class)->findBy(
            ['task' => $task, 'type' => 'comment'],
            ['id' => 'DESC'],
            self::HISTORY_LIMIT,
        );

        return array_reverse($rows);
    }

    /** A file uploaded through /files/upload that belongs to the user or to the company. */
    private function attachment(mixed $fileId, People $user, People $company): ?File
    {
        if (!is_numeric($fileId) || (int) $fileId < 1) {
            return null;
        }
        $file = $this->em->getRepository(File::class)->find((int) $fileId);
        $owner = $file?->getPeople()?->getId();
        if (!$file instanceof File || !in_array($owner, [$user->getId(), $company->getId()], true)) {
            throw new \InvalidArgumentException('file not found');
        }

        return $file;
    }

    /** Reconnects when the server dropped an idle connection (DBAL reconnects lazily after close()). */
    private function ensureConnection(): void
    {
        $connection = $this->em->getConnection();
        try {
            $connection->executeQuery('SELECT 1');
        } catch (\Throwable) {
            $connection->close();
        }
    }

    /** Tools run between LLM calls, after an idle period of possibly more than wait_timeout. */
    /** @param list<string> $used tool names, in call order (logged when the run fails) */
    private function keepingConnection(callable $executor, array &$used): callable
    {
        return function (string $name, array $args) use ($executor, &$used): string {
            $used[] = $name;
            $this->ensureConnection();

            return $executor($name, $args);
        };
    }

    private function setStatus(?TaskInteration $interaction, string $status, bool $flush = true): void
    {
        if ($interaction === null) {
            return;
        }
        $interaction->setStatus($status);
        if ($flush) {
            $this->em->flush();
        }
    }

    private function currentPeople(): People
    {
        $auth = $this->security->getUser();
        $user = $auth instanceof User ? $auth->getPeople() : ($auth instanceof People ? $auth : null);
        if (!$user instanceof People) {
            throw new \RuntimeException('Authenticated People user required');
        }

        return $user;
    }

    private function isEmployee(?int $companyId): bool
    {
        $allowed = array_map('intval', array_column($this->companyScopeProvider?->listForCurrentUser() ?? [], 'id'));

        return $companyId ? in_array($companyId, $allowed, true) : $allowed !== [];
    }

    private function resolveCompany(?int $companyId, bool $skipUserScope = false): People
    {
        if ($companyId !== null && $companyId > 0) {
            $company = $this->em->getRepository(People::class)->find($companyId);
            if (!$company instanceof People) {
                throw new \InvalidArgumentException('company_id not found');
            }
            if (!$skipUserScope && !$this->isEmployee($companyId)) {
                throw new \InvalidArgumentException('company_id not in user scope');
            }

            return $company;
        }
        $first = $this->companyScopeProvider?->listForCurrentUser()[0]['id'] ?? null;
        $company = $first ? $this->em->getRepository(People::class)->find((int) $first) : null;
        if (!$company instanceof People) {
            throw new \RuntimeException('No accessible company for current user');
        }

        return $company;
    }

    private function findTask(int $taskId): ?Task
    {
        $task = $this->em->getRepository(Task::class)->find($taskId);

        return $task instanceof Task ? $task : null;
    }

    private function inCompany(?Task $task, People $company): Task
    {
        if (!$task || (int) $task->getProvider()?->getId() !== (int) $company->getId()) {
            throw new \InvalidArgumentException('task_id not in company scope');
        }

        return $task;
    }

    /** Internal chats are private to their author. */
    private function ownInternalChat(int $taskId, People $user, People $company): Task
    {
        $task = $this->inCompany($this->findTask($taskId), $company);
        if (!$this->isInternalChat($task)) {
            throw new \InvalidArgumentException('Customer conversations are answered in CRM / Support');
        }
        if ((int) $task->getRegisteredBy()?->getId() !== (int) $user->getId()) {
            throw new \InvalidArgumentException('task_id not owned by current user');
        }

        return $task;
    }

    private function customerTicket(int $taskId, People $company): Task
    {
        $task = $this->inCompany($this->findTask($taskId), $company);
        if ($this->isInternalChat($task) || !in_array($task->getType(), ['ia', 'relationship', 'support'], true)) {
            throw new \InvalidArgumentException('task is not a customer conversation');
        }

        return $task;
    }

    private function newInternalChat(People $user, People $company, string $provider, string $model, string $firstMessage): Task
    {
        $task = $this->newTask('ia', $user, $company, $firstMessage);
        $task->setClient($user);
        $task->setAnnounce(['channel' => 'mcp', 'ai_provider' => $provider, 'model' => $model]);
        $this->em->flush();

        return $task;
    }

    private function newTask(string $type, People $user, People $company, string $firstMessage): Task
    {
        $status = $this->em->getRepository(Status::class)->findOneBy(['context' => $type, 'status' => 'open']);
        if (!$status instanceof Status) {
            throw new \RuntimeException("Status context={$type} open not seeded");
        }
        $task = new Task();
        $task->setType($type);
        $task->setName(mb_substr($firstMessage, 0, 50));
        $task->setRegisteredBy($user);
        $task->setProvider($company);
        $task->setTaskStatus($status);
        $this->em->persist($task);

        return $task;
    }

    private function addInteraction(Task $task, People $by, string $body, string $visibility, string $status): TaskInteration
    {
        $row = new TaskInteration();
        $row->setTask($task);
        $row->setRegisteredBy($by);
        $row->setType('comment');
        $row->setBody($body);
        $row->setVisibility($visibility);
        $row->setStatus($status);
        $row->setRead(0);
        $row->setNotified(0);
        $this->em->persist($row);

        return $row;
    }
}
