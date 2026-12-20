<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\Notification;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Events of the Trello webhook (api-platform-mcp#166). Board lists mirror the GitHub columns: Backlog, Ready,
 * Working, In Review, Deploy, Done and Blocked.
 *
 * - card created in, or moved to, the open list (default "Ready") opens a task in the company;
 * - card moved to the reopen list (default "Deploy") reopens the task linked to it;
 * - any other event becomes a private note on the linked task and a notification to its responsible.
 *
 * The card is linked to the task by the marker "[trello:<card id>]" in the first note of the task.
 *
 * Only events of a company that connected Trello, sent to its secret webhook key and coming from one of its
 * registered boards are applied (authorized()); everything else is ignored.
 */
class McpTrelloWebhook
{
    public const DEFAULT_OPEN_LIST = 'Ready';
    public const DEFAULT_REOPEN_LIST = 'Deploy';
    public const TASK_TYPE = 'support';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StatusService $statusService,
        private readonly McpTrelloClient $trello,
        private readonly ?TicketRulesService $ticketRules = null,
    ) {
    }

    /** @param array<string, string> $settings company "TRELLO" config */
    public static function openList(array $settings): string
    {
        return ($settings['OPEN_LIST'] ?? '') !== '' ? $settings['OPEN_LIST'] : self::DEFAULT_OPEN_LIST;
    }

    /** @param array<string, string> $settings */
    public static function reopenList(array $settings): string
    {
        return ($settings['REOPEN_LIST'] ?? '') !== '' ? $settings['REOPEN_LIST'] : self::DEFAULT_REOPEN_LIST;
    }

    /**
     * What a Trello action means for the company (pure: no I/O).
     *
     * @param array<string, mixed> $payload webhook body
     * @param array<string, string> $settings
     * @return array{action: 'open'|'reopen'|'notify'|'ignore', card_id?: string, title?: string, url?: string, desc?: string, message?: string}
     */
    public static function decide(array $payload, array $settings = []): array
    {
        $action = is_array($payload['action'] ?? null) ? $payload['action'] : [];
        $data = is_array($action['data'] ?? null) ? $action['data'] : [];
        $card = is_array($data['card'] ?? null) ? $data['card'] : [];
        $cardId = (string) ($card['id'] ?? '');
        if (preg_match(McpTrelloClient::ID, $cardId) !== 1) {
            return ['action' => 'ignore'];
        }
        $type = (string) ($action['type'] ?? '');
        $who = (string) ($action['memberCreator']['fullName'] ?? $action['memberCreator']['username'] ?? 'alguém');
        $title = trim((string) ($card['name'] ?? '')) ?: 'sem título';
        $url = isset($card['shortLink']) && preg_match('/^[A-Za-z0-9]{1,16}$/', (string) $card['shortLink']) === 1
            ? 'https://trello.com/c/' . $card['shortLink'] : '';
        $base = ['card_id' => $cardId, 'title' => $title, 'url' => $url, 'desc' => (string) ($card['desc'] ?? '')];
        $same = static fn (mixed $list, string $name) => mb_strtolower(trim((string) $list)) === mb_strtolower(trim($name));

        $list = null;
        if ($type === 'createCard') {
            $list = (string) ($data['list']['name'] ?? '');
            if ($same($list, self::openList($settings))) {
                return ['action' => 'open'] + $base + ['message' => "Card *{$title}* criado em *{$list}* por *{$who}*"];
            }
            $message = "Card *{$title}* criado em *{$list}* por *{$who}*";
        } elseif ($type === 'updateCard' && isset($data['listAfter']['name'])) {
            $list = (string) $data['listAfter']['name'];
            $message = "Card *{$title}* movido para *{$list}* por *{$who}*";
            if ($same($list, self::openList($settings))) {
                return ['action' => 'open'] + $base + ['message' => $message];
            }
            if ($same($list, self::reopenList($settings))) {
                return ['action' => 'reopen'] + $base + ['message' => $message];
            }
        } elseif ($type === 'commentCard') {
            $message = "*{$who}* comentou no card *{$title}*: " . mb_substr(trim((string) ($data['text'] ?? '')), 0, 500);
        } else {
            $message = self::label($type) . " no card *{$title}* por *{$who}*";
        }

        return ['action' => 'notify'] + $base + ['message' => $message];
    }

    /**
     * Whether a validly signed event really belongs to the company (pure: no I/O). Trello signs with the app secret
     * shared by every company, so the signature does not tell which company registered the webhook.
     *
     * @param array<string, string> $settings company "TRELLO" config
     * @param array<string, mixed> $payload
     */
    public static function authorized(array $settings, array $payload, string $hookKey): bool
    {
        if (!McpTrelloClient::validHookKey($settings['WEBHOOK_KEY'] ?? '', $hookKey)) {
            return false;
        }
        $boards = McpTrelloClient::boards($settings);
        $ids = array_filter([
            is_array($payload['model'] ?? null) ? (string) ($payload['model']['id'] ?? '') : '',
            is_array($payload['action']['data']['board'] ?? null) ? (string) ($payload['action']['data']['board']['id'] ?? '') : '',
        ], static fn (string $id) => $id !== '');
        if ($boards === [] || $ids === []) {
            return false;
        }
        foreach ($ids as $id) {
            if (!in_array($id, $boards, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Applies the action to the company.
     *
     * @param array<string, mixed> $payload
     * @return array{action: string, task_id?: int}
     */
    public function handle(People $company, array $payload, string $hookKey = ''): array
    {
        $credentials = $this->trello->credentials($company);
        if ($credentials === null || !self::authorized($credentials['settings'], $payload, $hookKey)) {
            return ['action' => 'ignore'];
        }
        $settings = $credentials['settings'];
        $decision = self::decide($payload, $settings);
        if ($decision['action'] === 'ignore') {
            return ['action' => 'ignore'];
        }
        $text = $decision['message'] . ($decision['url'] !== '' ? ' — ' . $decision['url'] : '');
        $task = $this->linkedTask($company, $decision['card_id']);

        if ($decision['action'] === 'open' && !$task instanceof Task) {
            $task = $this->openTask($company, $decision, $text);

            return ['action' => 'open', 'task_id' => (int) $task->getId()];
        }
        if (!$task instanceof Task) {
            return ['action' => 'ignore'];
        }
        if ($decision['action'] === 'reopen' || $decision['action'] === 'open') {
            $task->setTaskStatus($this->statusService->discoveryStatus('open', 'open', (string) $task->getType()));
        }
        $this->note($task, $company, $text);
        $this->notify($task, $text);
        $this->em->flush();

        return ['action' => $decision['action'] === 'open' ? 'reopen' : $decision['action'], 'task_id' => (int) $task->getId()];
    }

    public static function marker(string $cardId): string
    {
        return '[trello:' . $cardId . ']';
    }

    private function linkedTask(People $company, string $cardId): ?Task
    {
        $note = $this->em->createQueryBuilder()
            ->select('i')->from(TaskInteration::class, 'i')->join('i.task', 't')
            ->where('t.provider = :company')->andWhere('i.body LIKE :marker')
            ->setParameter('company', $company)->setParameter('marker', '%' . self::marker($cardId) . '%')
            ->orderBy('i.id', 'ASC')->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();

        return $note instanceof TaskInteration ? $note->getTask() : null;
    }

    /** @param array{card_id: string, title: string, url: string, desc: string} $decision */
    private function openTask(People $company, array $decision, string $text): Task
    {
        $task = new Task();
        $task->setType(self::TASK_TYPE);
        $task->setName(mb_substr($decision['title'], 0, 50));
        $task->setRegisteredBy($company);
        $task->setClient($company);
        $task->setProvider($company);
        $task->setTaskStatus($this->statusService->discoveryStatus('open', 'open', self::TASK_TYPE));
        $this->em->persist($task);
        $this->em->flush();
        if ($this->ticketRules && ($responsible = $this->ticketRules->pickResponsible($task))) {
            $task->setTaskFor($responsible);
        }
        $body = trim(self::marker($decision['card_id']) . ' ' . $text . "\n\n" . mb_substr($decision['desc'], 0, 8000));
        $this->note($task, $company, $body);
        $this->notify($task, $text);
        $this->em->flush();

        return $task;
    }

    private function note(Task $task, People $company, string $body): void
    {
        $note = new TaskInteration();
        $note->setTask($task);
        $note->setRegisteredBy($company);
        $note->setType('comment');
        $note->setVisibility('private');
        $note->setBody($body);
        $note->setStatus('done');
        $note->setRead(0);
        $note->setNotified(0);
        $this->em->persist($note);
    }

    private function notify(Task $task, string $text): void
    {
        $responsible = $task->getTaskFor();
        if (!$responsible instanceof People) {
            return;
        }
        $notification = new Notification();
        $notification->setPeople($responsible);
        $notification->setNotification(mb_substr($text, 0, 1000));
        $notification->setRoute('tasks');
        $notification->setRouteId((int) $task->getId());
        $notification->setRead(false);
        $this->em->persist($notification);
    }

    private static function label(string $type): string
    {
        return [
            'updateCard' => 'Atualização', 'addLabelToCard' => 'Etiqueta adicionada', 'removeLabelFromCard' => 'Etiqueta removida',
            'addChecklistToCard' => 'Checklist adicionado', 'updateCheckItemStateOnCard' => 'Item de checklist atualizado',
            'addMemberToCard' => 'Membro adicionado', 'removeMemberFromCard' => 'Membro removido', 'deleteCard' => 'Card excluído',
            'addAttachmentToCard' => 'Anexo adicionado',
        ][$type] ?? 'Evento ' . $type;
    }
}
