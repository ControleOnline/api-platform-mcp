<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Trello as MCP tools (api-platform-mcp#166): read boards, lists, cards, comments, checklists and labels; create,
 * edit, move and comment cards. Multi-tenant like the other integrations: every call names company_id, the user
 * must have access to it, and only that company's Trello token (McpTrelloClient) is used.
 */
class McpTrelloTools implements McpToolProviderInterface
{
    public const WRITES = [
        'trello_create_card', 'trello_update_card', 'trello_move_card', 'trello_comment', 'trello_add_checklist',
        'trello_set_check_item', 'trello_add_label', 'trello_create_label', 'trello_register_webhook',
    ];
    public const LABEL_COLORS = ['green', 'yellow', 'orange', 'red', 'purple', 'blue', 'sky', 'lime', 'pink', 'black'];
    private const CARD_FIELDS = 'name,desc,idList,idBoard,idLabels,idMembers,due,dueComplete,closed,shortUrl,dateLastActivity';

    public function __construct(
        private readonly McpTrelloClient $trello,
        private readonly PeopleRoleService $roles,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function definitions(bool $writeEnabled): array
    {
        if (!$this->roles->getCurrentPeople() instanceof People) {
            return [];
        }
        $company = ['company_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Company id from list_my_companies.']];
        $id = static fn (string $what) => ['type' => 'string', 'pattern' => '^[0-9a-fA-F]{24}$', 'description' => "Trello {$what} id."];
        $card = ['card_id' => $id('card')];
        $specs = [
            ['trello_status', 'Trello connection of the company (connected member, open/reopen lists). Never returns tokens.', [], []],
            ['trello_connect_url', 'Link the user opens to connect (or reconnect) the company Trello through the "Controle Online" Trello app. Single use; afterwards call trello_confirm_connection.', [], []],
            ['trello_confirm_connection', 'Activates the Trello account authorized through your latest trello_connect_url. Name the Trello username shown as pending in trello_status.',
                ['member' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'description' => 'Trello username you expect to have connected.']], ['member']],
            ['trello_boards', 'Open Trello boards of the connected member.', [], []],
            ['trello_board', 'One board with its open lists (columns) and labels.', ['board_id' => $id('board')], ['board_id']],
            ['trello_cards', 'Open cards of a list (list_id) or of a whole board (board_id).', ['board_id' => $id('board'), 'list_id' => $id('list')], []],
            ['trello_card', 'One card with labels, checklists (items and state) and the latest comments.', $card, ['card_id']],
        ];
        if ($writeEnabled) {
            $text = static fn (int $max) => ['type' => 'string', 'minLength' => 1, 'maxLength' => $max];
            $specs[] = ['trello_create_card', 'Creates a card at the end of a list.', ['list_id' => $id('list'), 'name' => $text(500), 'desc' => $text(16000),
                'due' => ['type' => 'string', 'description' => 'ISO-8601 due date.'], 'label_ids' => ['type' => 'array', 'items' => $id('label'), 'maxItems' => 20]], ['list_id', 'name']];
            $specs[] = ['trello_update_card', 'Edits name, description, due date, done flag or archives (closed) a card.', $card + ['name' => $text(500), 'desc' => ['type' => 'string', 'maxLength' => 16000],
                'due' => ['type' => ['string', 'null']], 'due_complete' => ['type' => 'boolean'], 'closed' => ['type' => 'boolean']], ['card_id']];
            $specs[] = ['trello_move_card', 'Moves a card to another list (by list_id, or by list_name on the same board, e.g. "In Review").', $card + ['list_id' => $id('list'), 'list_name' => $text(100)], ['card_id']];
            $specs[] = ['trello_comment', 'Adds a comment to a card.', $card + ['text' => $text(16000)], ['card_id', 'text']];
            $specs[] = ['trello_add_checklist', 'Adds a checklist with items to a card.', $card + ['name' => $text(200), 'items' => ['type' => 'array', 'items' => $text(500), 'maxItems' => 50]], ['card_id', 'name']];
            $specs[] = ['trello_set_check_item', 'Marks a checklist item complete or incomplete.', $card + ['check_item_id' => $id('checklist item'), 'complete' => ['type' => 'boolean']], ['card_id', 'check_item_id', 'complete']];
            $specs[] = ['trello_add_label', 'Adds an existing board label to a card.', $card + ['label_id' => $id('label')], ['card_id', 'label_id']];
            $specs[] = ['trello_create_label', 'Creates a label on a board.', ['board_id' => $id('board'), 'name' => $text(100), 'color' => ['type' => 'string', 'enum' => self::LABEL_COLORS]], ['board_id', 'name']];
            $specs[] = ['trello_register_webhook', 'Registers the Controle Online webhook on a board: a card created in or moved to the open list opens a task; other events notify the responsible.', ['board_id' => $id('board')], ['board_id']];
        }

        return array_map(static fn (array $s): array => ['name' => $s[0], 'description' => $s[1], 'inputSchema' => [
            'type' => 'object', 'properties' => $company + $s[2], 'required' => ['company_id', ...$s[3]], 'additionalProperties' => false,
        ]], $specs);
    }

    public function call(string $name, array $arguments, bool $writeEnabled): mixed
    {
        if (in_array($name, self::WRITES, true) && !$writeEnabled) {
            throw new \InvalidArgumentException('Trello writes are disabled on this server.');
        }
        $company = $this->company($arguments['company_id'] ?? null);
        $a = $arguments;

        return match ($name) {
            'trello_status' => $this->status($company),
            'trello_connect_url' => ['url' => $this->trello->authorizeUrl($company, (int) $this->roles->getCurrentPeople()?->getId())],
            'trello_confirm_connection' => ['connected' => true, 'member' => $this->trello->confirm($company, (int) $this->roles->getCurrentPeople()?->getId(), self::text($a, 'member', 100))],
            'trello_boards' => array_map(self::board(...), (array) $this->trello->call($company, 'GET', '/members/me/boards', ['filter' => 'open', 'fields' => 'name,shortUrl,closed'])),
            'trello_board' => $this->boardDetail($company, self::id($a, 'board_id')),
            'trello_cards' => $this->cards($company, $a),
            'trello_card' => $this->card($company, self::id($a, 'card_id')),
            'trello_create_card' => self::cardSummary($this->trello->call($company, 'POST', '/cards', [], array_filter([
                'idList' => self::id($a, 'list_id'),
                'name' => self::text($a, 'name', 500),
                'desc' => self::optionalText($a, 'desc', 16000),
                'due' => self::optionalText($a, 'due', 40),
                'idLabels' => isset($a['label_ids']) ? implode(',', array_map(static fn ($v) => self::id(['v' => $v], 'v'), (array) $a['label_ids'])) : null,
            ], static fn ($v) => $v !== null && $v !== ''))),
            'trello_update_card' => self::cardSummary($this->trello->call($company, 'PUT', '/cards/' . self::id($a, 'card_id'), [], self::cardChanges($a))),
            'trello_move_card' => $this->move($company, $a),
            'trello_comment' => ['id' => (string) ($this->trello->call($company, 'POST', '/cards/' . self::id($a, 'card_id') . '/actions/comments', [], ['text' => self::text($a, 'text', 16000)])['id'] ?? '')],
            'trello_add_checklist' => $this->checklist($company, $a),
            'trello_set_check_item' => self::checkItem($this->trello->call($company, 'PUT', '/cards/' . self::id($a, 'card_id') . '/checkItem/' . self::id($a, 'check_item_id'), [], [
                'state' => self::bool($a, 'complete') ? 'complete' : 'incomplete',
            ])),
            'trello_add_label' => ['labels' => $this->trello->call($company, 'POST', '/cards/' . self::id($a, 'card_id') . '/idLabels', [], ['value' => self::id($a, 'label_id')])],
            'trello_create_label' => self::label($this->trello->call($company, 'POST', '/labels', [], array_filter([
                'idBoard' => self::id($a, 'board_id'), 'name' => self::text($a, 'name', 100), 'color' => self::color($a),
            ], static fn ($v) => $v !== null))),
            'trello_register_webhook' => $this->registerWebhook($company, self::id($a, 'board_id')),
            default => throw new \InvalidArgumentException("Unknown tool: {$name}"),
        };
    }

    private function company(mixed $id): People
    {
        if (!is_int($id) || $id < 1) {
            throw new \InvalidArgumentException('company_id is required');
        }
        $company = $this->em->find(People::class, $id);
        if (!$company instanceof People || !$this->roles->canAccessCompany($company)) {
            throw new \InvalidArgumentException('Company not found or not accessible.');
        }

        return $company;
    }

    /** @return array<string, mixed> */
    private function status(People $company): array
    {
        $credentials = $this->trello->credentials($company);
        $settings = $credentials['settings'] ?? [];
        $raw = $this->trello->settings($company);

        // The webhook URL is not returned: its key is the secret that ties the webhook to the company.
        return [
            'connected' => $credentials !== null,
            'member' => $settings['MEMBER'] ?? null,
            'pending_member' => ($raw['PENDING_TOKEN'] ?? '') !== '' ? ($raw['PENDING_MEMBER'] ?? null) : null,
            'pending_started_by_you' => ($raw['PENDING_TOKEN'] ?? '') !== '' && (int) ($raw['PENDING_PEOPLE'] ?? 0) === (int) $this->roles->getCurrentPeople()?->getId(),
            'open_list' => McpTrelloWebhook::openList($settings),
            'reopen_list' => McpTrelloWebhook::reopenList($settings),
            'webhook_boards' => McpTrelloClient::boards($settings),
        ];
    }

    /** @return array<string, mixed> */
    private function boardDetail(People $company, string $boardId): array
    {
        $board = (array) $this->trello->call($company, 'GET', '/boards/' . $boardId, [
            'fields' => 'name,shortUrl,closed', 'lists' => 'open', 'list_fields' => 'name,pos', 'labels' => 'all', 'label_fields' => 'name,color',
        ]);

        return self::board($board) + [
            'lists' => array_map(static fn ($l) => ['id' => $l['id'] ?? '', 'name' => $l['name'] ?? ''], (array) ($board['lists'] ?? [])),
            'labels' => array_map(self::label(...), (array) ($board['labels'] ?? [])),
        ];
    }

    /** @param array<string, mixed> $a */
    private function cards(People $company, array $a): array
    {
        if (isset($a['list_id'])) {
            $path = '/lists/' . self::id($a, 'list_id') . '/cards';
        } elseif (isset($a['board_id'])) {
            $path = '/boards/' . self::id($a, 'board_id') . '/cards/open';
        } else {
            throw new \InvalidArgumentException('board_id or list_id is required');
        }

        return array_map(self::cardSummary(...), (array) $this->trello->call($company, 'GET', $path, ['fields' => self::CARD_FIELDS]));
    }

    /** @return array<string, mixed> */
    private function card(People $company, string $cardId): array
    {
        $card = (array) $this->trello->call($company, 'GET', '/cards/' . $cardId, [
            'fields' => self::CARD_FIELDS, 'labels' => 'true', 'list' => 'true', 'checklists' => 'all',
            'actions' => 'commentCard', 'actions_limit' => 20,
        ]);

        return self::cardSummary($card) + [
            'list' => $card['list']['name'] ?? null,
            'labels' => array_map(self::label(...), (array) ($card['labels'] ?? [])),
            'checklists' => array_map(static fn ($c) => [
                'id' => $c['id'] ?? '', 'name' => $c['name'] ?? '',
                'items' => array_map(self::checkItem(...), (array) ($c['checkItems'] ?? [])),
            ], (array) ($card['checklists'] ?? [])),
            'comments' => array_map(static fn ($c) => [
                'by' => $c['memberCreator']['fullName'] ?? $c['memberCreator']['username'] ?? null,
                'date' => $c['date'] ?? null,
                'text' => $c['data']['text'] ?? '',
            ], (array) ($card['actions'] ?? [])),
        ];
    }

    /** @param array<string, mixed> $a */
    private function move(People $company, array $a): array
    {
        $cardId = self::id($a, 'card_id');
        if (isset($a['list_id'])) {
            $listId = self::id($a, 'list_id');
        } else {
            $wanted = mb_strtolower(self::text($a, 'list_name', 100));
            $card = (array) $this->trello->call($company, 'GET', '/cards/' . $cardId, ['fields' => 'idBoard']);
            $lists = (array) $this->trello->call($company, 'GET', '/boards/' . self::id($card, 'idBoard') . '/lists', ['filter' => 'open', 'fields' => 'name']);
            $match = array_values(array_filter($lists, static fn ($l) => mb_strtolower(trim((string) ($l['name'] ?? ''))) === $wanted));
            $listId = (string) ($match[0]['id'] ?? throw new \InvalidArgumentException('List "' . $a['list_name'] . '" not found on the card board.'));
        }

        return self::cardSummary($this->trello->call($company, 'PUT', '/cards/' . $cardId, [], ['idList' => $listId, 'pos' => 'top']));
    }

    /** @param array<string, mixed> $a */
    private function checklist(People $company, array $a): array
    {
        $checklist = (array) $this->trello->call($company, 'POST', '/checklists', [], ['idCard' => self::id($a, 'card_id'), 'name' => self::text($a, 'name', 200)]);
        $checklistId = self::id($checklist, 'id');
        $items = [];
        foreach ((array) ($a['items'] ?? []) as $item) {
            $items[] = self::checkItem($this->trello->call($company, 'POST', '/checklists/' . $checklistId . '/checkItems', [], ['name' => self::text(['v' => $item], 'v', 500)]));
        }

        return ['id' => $checklistId, 'name' => $checklist['name'] ?? '', 'items' => $items];
    }

    /** @return array<string, mixed> */
    private function registerWebhook(People $company, string $boardId): array
    {
        $hook = (array) $this->trello->call($company, 'POST', '/webhooks', [], [
            'callbackURL' => McpTrelloClient::webhookUrl((int) $company->getId(), $this->trello->webhookKey($company)),
            'idModel' => $boardId,
            'description' => 'Controle Online',
        ]);
        // Events are accepted only from the boards saved here (McpTrelloWebhook::authorized).
        $boards = McpTrelloClient::boards($this->trello->settings($company));
        $boards = array_values(array_unique([...$boards, $boardId]));
        $this->trello->save($company, ['BOARD' => $boardId, 'BOARDS' => implode(',', $boards), 'WEBHOOK' => (string) ($hook['id'] ?? '')]);

        // The callback URL is not echoed: its key is a per-company secret.
        return ['id' => $hook['id'] ?? null, 'board_id' => $boardId, 'active' => $hook['active'] ?? null, 'boards' => $boards];
    }

    /** @param array<string, mixed> $a */
    private static function cardChanges(array $a): array
    {
        $changes = [];
        if (array_key_exists('name', $a)) {
            $changes['name'] = self::text($a, 'name', 500);
        }
        if (array_key_exists('desc', $a)) {
            $changes['desc'] = mb_substr((string) $a['desc'], 0, 16000);
        }
        if (array_key_exists('due', $a)) {
            $changes['due'] = $a['due'] === null ? null : self::text($a, 'due', 40);
        }
        foreach (['due_complete' => 'dueComplete', 'closed' => 'closed'] as $field => $trelloField) {
            if (array_key_exists($field, $a)) {
                $changes[$trelloField] = self::bool($a, $field);
            }
        }
        if ($changes === []) {
            throw new \InvalidArgumentException('Nothing to change.');
        }

        return $changes;
    }

    /** @return array<string, mixed> */
    private static function cardSummary(mixed $card): array
    {
        $card = (array) $card;

        return array_filter([
            'id' => $card['id'] ?? null, 'name' => $card['name'] ?? null, 'desc' => $card['desc'] ?? null,
            'list_id' => $card['idList'] ?? null, 'board_id' => $card['idBoard'] ?? null, 'label_ids' => $card['idLabels'] ?? null,
            'due' => $card['due'] ?? null, 'due_complete' => $card['dueComplete'] ?? null, 'closed' => $card['closed'] ?? null,
            'url' => $card['shortUrl'] ?? $card['url'] ?? null, 'last_activity' => $card['dateLastActivity'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    private static function board(mixed $b): array
    {
        return ['id' => $b['id'] ?? '', 'name' => $b['name'] ?? '', 'url' => $b['shortUrl'] ?? $b['url'] ?? null];
    }

    private static function label(mixed $l): array
    {
        return ['id' => $l['id'] ?? '', 'name' => $l['name'] ?? '', 'color' => $l['color'] ?? null];
    }

    private static function checkItem(mixed $i): array
    {
        return ['id' => $i['id'] ?? '', 'name' => $i['name'] ?? '', 'complete' => ($i['state'] ?? '') === 'complete'];
    }

    /** @param array<string, mixed> $a */
    private static function id(array $a, string $field): string
    {
        $value = $a[$field] ?? null;
        if (!is_string($value) || preg_match(McpTrelloClient::ID, $value) !== 1) {
            throw new \InvalidArgumentException("{$field} must be a Trello id (24 hex characters).");
        }

        return $value;
    }

    /** @param array<string, mixed> $a */
    private static function text(array $a, string $field, int $max): string
    {
        $value = $a[$field] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException("{$field} is required");
        }

        return mb_substr(trim($value), 0, $max);
    }

    /** @param array<string, mixed> $a */
    private static function optionalText(array $a, string $field, int $max): ?string
    {
        return isset($a[$field]) ? self::text($a, $field, $max) : null;
    }

    /** @param array<string, mixed> $a */
    private static function bool(array $a, string $field): bool
    {
        if (!is_bool($a[$field] ?? null)) {
            throw new \InvalidArgumentException("{$field} must be true or false");
        }

        return $a[$field];
    }

    /** @param array<string, mixed> $a */
    private static function color(array $a): ?string
    {
        $color = $a['color'] ?? null;
        if ($color !== null && !in_array($color, self::LABEL_COLORS, true)) {
            throw new \InvalidArgumentException('color must be one of: ' . implode(', ', self::LABEL_COLORS));
        }

        return $color;
    }
}
