<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Paperclip (ia.controleonline.com), where the AI agents work the GitHub issues of the system, as MCP tools
 * (app-community#1781, #1878): issues, runs and the status of the agents; comment, change the status or open an
 * issue (write policy of the MCP). Only for the platform super admin. Credentials only on the server: PAPERCLIP_URL
 * and PAPERCLIP_API_KEY (board key of a dedicated Paperclip user); PAPERCLIP_COMPANY_ID is optional.
 *
 * Every AI (the company's attendance AI included) reaches Paperclip only through these tools.
 */
class McpPaperclipTools implements McpToolProviderInterface
{
    public const ISSUES = 'paperclip_issues';
    public const ISSUE = 'paperclip_issue';
    public const RUNS = 'paperclip_runs';
    public const COMMENT = 'paperclip_comment';
    public const UPDATE = 'paperclip_update_issue';
    public const CREATE = 'paperclip_create_issue';
    public const AGENTS = 'paperclip_agents';
    public const WRITES = [self::COMMENT, self::UPDATE, self::CREATE];
    public const NAMES = [self::ISSUES, self::ISSUE, self::RUNS, self::AGENTS, self::COMMENT, self::UPDATE, self::CREATE];
    public const CONFIRM_RULE = 'If the user himself asked for it (his own message says what to create or change), that request IS '
        . 'the confirmation: call with confirm=true right away. Ask first only when you are the one proposing it. Call it '
        . 'once per item and never say it was done without an OK result.';
    public const ACTIVE = 'todo,in_progress,in_review,blocked';
    public const STATUSES = ['backlog', 'todo', 'in_progress', 'in_review', 'blocked', 'done', 'cancelled'];

    /** @var callable(string, string, array<string, mixed>|null): array{status: int, body: mixed} */
    private $http;
    private ?string $companyId = null;
    /** @var array<string, string>|null */
    private ?array $agentNames = null;

    public function __construct(private readonly PeopleRoleService $roles, ?callable $http = null)
    {
        $this->http = $http ?? self::request(...);
    }

    public static function enabled(): bool
    {
        return self::env('PAPERCLIP_URL') !== '' && self::env('PAPERCLIP_API_KEY') !== '';
    }

    public function definitions(bool $writeEnabled): array
    {
        if (!self::enabled() || !$this->superAdmin()) {
            return [];
        }
        $confirm = ['type' => 'boolean', 'description' => 'true when the user asked for it himself or confirmed your summary.'];
        $issue = ['type' => 'string', 'description' => 'Paperclip identifier (e.g. CON-785) or id.'];

        $tools = [
            [
                'name' => self::ISSUES,
                'description' => 'Super admin only: Paperclip, where the AI agents work the GitHub issues of the system. Lists '
                    . 'its issues (identifier, title, status, agent, last update). Search by text, e.g. "app-community#1785", '
                    . 'or a word of the title. Default: the active ones (todo, in progress, in review, blocked).',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Text to search (GitHub reference, title words). Optional.'],
                    'status' => ['type' => 'string', 'description' => 'Comma-separated: ' . implode(', ', self::STATUSES) . '. Default: active ones.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
                ], 'additionalProperties' => false],
            ],
            [
                'name' => self::ISSUE,
                'description' => 'Super admin only: one Paperclip issue in detail (status, agent, description) with its latest comments, '
                    . 'to tell him how the work is going.',
                'inputSchema' => ['type' => 'object', 'properties' => ['issue' => $issue], 'required' => ['issue'], 'additionalProperties' => false],
            ],
            [
                'name' => self::RUNS,
                'description' => 'Super admin only: the latest runs of the Paperclip AI agents (agent, status, start/end, issue), '
                    . 'to tell him what the AI is executing now or what failed.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'failures_only' => ['type' => 'boolean', 'description' => 'Only the latest failures.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
                ], 'additionalProperties' => false],
            ],
            [
                'name' => self::AGENTS,
                'description' => 'Super admin only: the Paperclip AI agents and their status (active, idle, running, paused, error), '
                    . 'role and last heartbeat, to tell him which agents are working, paused or failing.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false],
            ],
            [
                'name' => self::COMMENT,
                'description' => 'Super admin only: write a comment on a Paperclip issue (e.g. an instruction to the agent). '
                    . self::CONFIRM_RULE,
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'issue' => $issue,
                    'body' => ['type' => 'string'],
                    'confirm' => $confirm,
                ], 'required' => ['issue', 'body', 'confirm'], 'additionalProperties' => false],
            ],
            [
                'name' => self::UPDATE,
                'description' => 'Super admin only: change the status of a Paperclip issue (e.g. todo to put it back in the queue, '
                    . 'cancelled), with an optional comment. ' . self::CONFIRM_RULE,
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'issue' => $issue,
                    'status' => ['type' => 'string', 'enum' => self::STATUSES],
                    'comment' => ['type' => 'string'],
                    'confirm' => $confirm,
                ], 'required' => ['issue', 'status', 'confirm'], 'additionalProperties' => false],
            ],
            [
                'name' => self::CREATE,
                'description' => 'Super admin only: open an issue in Paperclip for the AI agents to work on. Answer with its identifier. '
                    . self::CONFIRM_RULE,
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'title' => ['type' => 'string'],
                    'description' => ['type' => 'string', 'description' => 'What to do; include the GitHub reference (e.g. app-community#1785) when there is one.'],
                    'confirm' => $confirm,
                ], 'required' => ['title', 'description', 'confirm'], 'additionalProperties' => false],
            ],
        ];

        return $writeEnabled ? $tools : array_values(array_filter($tools, static fn (array $t) => !in_array($t['name'], self::WRITES, true)));
    }

    public function call(string $name, array $arguments, bool $writeEnabled): mixed
    {
        if (!self::enabled()) {
            throw new \InvalidArgumentException('Paperclip is not configured on this server.');
        }
        $admin = $this->roles->getCurrentPeople();
        if (!$admin instanceof People || !$this->roles->isSuperAdmin($admin)) {
            throw new \InvalidArgumentException('Only the platform super admin may use the Paperclip tools.');
        }
        if (in_array($name, self::WRITES, true) && !$writeEnabled) {
            throw new \InvalidArgumentException('Write operations are disabled.');
        }

        return match ($name) {
            self::ISSUES => $this->issues($arguments),
            self::ISSUE => $this->issue((string) ($arguments['issue'] ?? '')),
            self::RUNS => $this->runs($arguments),
            self::AGENTS => $this->agentList(),
            self::COMMENT => $this->comment($arguments, $admin),
            self::UPDATE => $this->update($arguments, $admin),
            self::CREATE => $this->create($arguments, $admin),
            default => throw new \InvalidArgumentException("Unknown tool: {$name}"),
        };
    }

    private function superAdmin(): bool
    {
        $people = $this->roles->getCurrentPeople();

        return $people instanceof People && $this->roles->isSuperAdmin($people);
    }

    private function agentList(): string
    {
        $rows = array_map(static fn (array $a) => array_filter([
            'agent' => $a['name'] ?? $a['id'] ?? null,
            'role' => $a['title'] ?? $a['role'] ?? null,
            'status' => $a['status'] ?? null,
            'last_heartbeat' => $a['lastHeartbeatAt'] ?? null,
            'paused_at' => $a['pausedAt'] ?? null,
            'pause_reason' => $a['pauseReason'] ?? null,
        ], static fn ($v) => $v !== null && $v !== ''), self::items($this->get('/api/companies/' . $this->company() . '/agents')));

        return $rows === [] ? 'No Paperclip agent found.' : (string) json_encode(['agents' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, mixed> $args */
    private function issues(array $args): string
    {
        $status = trim((string) ($args['status'] ?? '')) ?: self::ACTIVE;
        foreach (explode(',', $status) as $s) {
            if (!in_array(trim($s), self::STATUSES, true)) {
                throw new \InvalidArgumentException('status must be one or more of: ' . implode(', ', self::STATUSES));
            }
        }
        $query = ['status' => $status, 'limit' => self::limit($args), 'sortField' => 'updated', 'sortDir' => 'desc'];
        $q = trim((string) ($args['query'] ?? ''));
        if ($q !== '') {
            $query['q'] = $q;
        }
        $body = $this->get('/api/companies/' . $this->company() . '/issues?' . http_build_query($query));
        $agents = $this->agents();
        $rows = array_map(fn (array $i) => self::summary($i, $agents), self::items($body));

        return $rows === []
            ? 'No Paperclip issue found' . ($q !== '' ? " for \"{$q}\"" : '') . " with status {$status}."
            : (string) json_encode(['issues' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function issue(string $ref): string
    {
        $ref = self::ref($ref);
        $issue = $this->get('/api/issues/' . rawurlencode($ref));
        $comments = $this->get('/api/issues/' . rawurlencode($ref) . '/comments?limit=5&order=desc');
        $out = self::summary(is_array($issue) ? $issue : [], $this->agents());
        $out['description'] = mb_substr(trim((string) ($issue['description'] ?? '')), 0, 1200);
        $out['latest_comments'] = array_map(static fn (array $c) => [
            'at' => $c['createdAt'] ?? null,
            'by' => $c['authorAgentName'] ?? $c['authorName'] ?? $c['authorType'] ?? null,
            'text' => mb_substr(trim((string) ($c['body'] ?? '')), 0, 600),
        ], array_slice(self::items($comments), 0, 5));

        return (string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, mixed> $args */
    private function runs(array $args): string
    {
        $query = ['limit' => self::limit($args)];
        if (!empty($args['failures_only'])) {
            $query['latestFailuresOnly'] = 'true';
        }
        $body = $this->get('/api/companies/' . $this->company() . '/heartbeat-runs?' . http_build_query($query));
        $agents = $this->agents();
        $rows = array_map(static fn (array $r) => array_filter([
            'run' => $r['id'] ?? null,
            'agent' => $agents[$r['agentId'] ?? ''] ?? $r['agentId'] ?? null,
            'status' => $r['status'] ?? null,
            'trigger' => is_string($r['triggerDetail'] ?? null) ? mb_substr($r['triggerDetail'], 0, 120) : null,
            'started' => $r['startedAt'] ?? null,
            'finished' => $r['finishedAt'] ?? null,
            'error' => isset($r['error']) ? mb_substr((string) (is_string($r['error']) ? $r['error'] : json_encode($r['error'])), 0, 300) : ($r['errorCode'] ?? null),
        ], static fn ($v) => $v !== null && $v !== ''), self::items($body));

        return $rows === [] ? 'No recent Paperclip run.' : (string) json_encode(['runs' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, mixed> $args */
    private function comment(array $args, People $admin): string
    {
        $ref = self::ref((string) ($args['issue'] ?? ''));
        $body = trim((string) ($args['body'] ?? ''));
        if ($body === '') {
            throw new \InvalidArgumentException('body is required.');
        }
        if (($args['confirm'] ?? false) !== true) {
            return "NOT SENT. Confirm with the user first: comment on {$ref}. Then call again with confirm=true.";
        }
        $this->send('POST', '/api/issues/' . rawurlencode($ref) . '/comments', ['body' => $body . self::signature($admin)]);

        return "OK: comment added to {$ref}.";
    }

    /** @param array<string, mixed> $args */
    private function update(array $args, People $admin): string
    {
        $ref = self::ref((string) ($args['issue'] ?? ''));
        $status = (string) ($args['status'] ?? '');
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('status must be one of: ' . implode(', ', self::STATUSES));
        }
        if (($args['confirm'] ?? false) !== true) {
            return "NOT CHANGED. Confirm with the user first: {$ref} -> {$status}. Then call again with confirm=true.";
        }
        $payload = ['status' => $status];
        $comment = trim((string) ($args['comment'] ?? ''));
        $payload['comment'] = ($comment !== '' ? $comment : "Status alterado para {$status}.") . self::signature($admin);
        $this->send('PATCH', '/api/issues/' . rawurlencode($ref), $payload);

        return "OK: {$ref} is now {$status}.";
    }

    /** @param array<string, mixed> $args */
    private function create(array $args, People $admin): string
    {
        $title = trim((string) ($args['title'] ?? ''));
        $description = trim((string) ($args['description'] ?? ''));
        if ($title === '' || $description === '') {
            throw new \InvalidArgumentException('title and description are required.');
        }
        if (($args['confirm'] ?? false) !== true) {
            return "NOT CREATED. Confirm with the user first: \"{$title}\". Then call again with confirm=true.";
        }
        $issue = $this->send('POST', '/api/companies/' . $this->company() . '/issues', [
            'title' => mb_substr($title, 0, 200),
            'description' => $description . self::signature($admin),
            'status' => 'todo',
        ]);

        return 'OK: Paperclip issue ' . ($issue['identifier'] ?? $issue['id'] ?? '?') . ' created: ' . self::url('/issues/' . ($issue['identifier'] ?? $issue['id'] ?? ''));
    }

    /** Agent id => name, to say who is working on what. @return array<string, string> */
    private function agents(): array
    {
        if ($this->agentNames !== null) {
            return $this->agentNames;
        }
        $this->agentNames = [];
        try {
            foreach (self::items($this->get('/api/companies/' . $this->company() . '/agents')) as $a) {
                if (isset($a['id'], $a['name'])) {
                    $this->agentNames[(string) $a['id']] = (string) $a['name'];
                }
            }
        } catch (\RuntimeException) {
            // Names are a nicety: ids are still returned.
        }

        return $this->agentNames;
    }

    private function company(): string
    {
        if ($this->companyId !== null) {
            return $this->companyId;
        }
        $configured = self::env('PAPERCLIP_COMPANY_ID');
        if ($configured !== '') {
            return $this->companyId = $configured;
        }
        $companies = self::items($this->get('/api/companies'));
        if (empty($companies[0]['id'])) {
            throw new \RuntimeException('Paperclip: no company available for this key.');
        }

        return $this->companyId = (string) $companies[0]['id'];
    }

    private function get(string $path): mixed
    {
        return $this->send('GET', $path, null);
    }

    /** @param array<string, mixed>|null $payload */
    private function send(string $method, string $path, ?array $payload): mixed
    {
        $response = ($this->http)($method, $path, $payload);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            $error = is_array($response['body']) ? (string) ($response['body']['error'] ?? '') : '';
            throw new \RuntimeException('Paperclip answered HTTP ' . $response['status'] . ($error !== '' ? ': ' . mb_substr($error, 0, 200) : '') . '.');
        }

        return $response['body'];
    }

    /** @return list<array<string, mixed>> */
    private static function items(mixed $body): array
    {
        if (!is_array($body)) {
            return [];
        }
        foreach (['items', 'issues', 'runs', 'comments', 'data', 'rows'] as $key) {
            if (isset($body[$key]) && is_array($body[$key])) {
                $body = $body[$key];
                break;
            }
        }

        return array_values(array_filter(array_is_list($body) ? $body : [], 'is_array'));
    }

    /**
     * @param array<string, mixed> $i
     * @param array<string, string> $agents
     * @return array<string, mixed>
     */
    private static function summary(array $i, array $agents = []): array
    {
        return array_filter([
            'issue' => $i['identifier'] ?? $i['id'] ?? null,
            'title' => $i['title'] ?? null,
            'status' => $i['status'] ?? null,
            'agent' => $agents[$i['assigneeAgentId'] ?? ''] ?? $i['executionAgentNameKey'] ?? null,
            'updated' => $i['updatedAt'] ?? null,
            'link' => isset($i['identifier']) ? self::url('/issues/' . $i['identifier']) : null,
        ], static fn ($v) => $v !== null && $v !== '');
    }

    private static function ref(string $ref): string
    {
        $ref = trim($ref);
        if (!preg_match('/^([A-Za-z]{2,10}-\d+|[0-9a-f-]{36})$/', $ref)) {
            throw new \InvalidArgumentException('issue must be a Paperclip identifier like CON-785 (use paperclip_issues to find it).');
        }

        // Identifiers are upper case (CON-785); UUIDs stay as they are.
        return strlen($ref) === 36 ? $ref : strtoupper($ref);
    }

    /** @param array<string, mixed> $args */
    private static function limit(array $args): int
    {
        return max(1, min(20, (int) ($args['limit'] ?? 10)));
    }

    private static function signature(People $admin): string
    {
        return sprintf("\n\n— %s pelo MCP da Controle Online", $admin->getName());
    }

    private static function url(string $path): string
    {
        return rtrim(self::env('PAPERCLIP_URL'), '/') . $path;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array{status: int, body: mixed}
     */
    private static function request(string $method, string $path, ?array $payload): array
    {
        $options = [
            'timeout' => 20,
            'http_errors' => false,
            'headers' => [
                'Authorization' => 'Bearer ' . self::env('PAPERCLIP_API_KEY'),
                'Accept' => 'application/json',
                'User-Agent' => 'ControleOnline-Api',
            ],
        ];
        if ($payload !== null) {
            $options['json'] = $payload;
        }
        try {
            $response = (new Client())->request($method, rtrim(self::env('PAPERCLIP_URL'), '/') . $path, $options);
        } catch (GuzzleException) {
            // The exception message may carry the request (and its headers): never pass it on.
            return ['status' => 0, 'body' => ['error' => 'Paperclip unreachable']];
        }

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getBody(), true)];
    }

    private static function env(string $key): string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return is_string($value) ? trim($value) : '';
    }
}
