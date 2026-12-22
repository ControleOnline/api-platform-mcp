<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;

/**
 * GitHub of the ControleOnline organization as MCP tools (app-community#1878): issues (list, read, create, comment)
 * and pull requests (list, read). Only for the platform super admin; the write tools follow the MCP write policy.
 * The token stays on the server (McpGithubClient). When the main company chose another ticket manager for the AI
 * (Jira, Trello, Notion, app-community#1819), ticket_manager_create_task opens the task there.
 * An issue created here is also put on the Project 1 "Controle Online" board in Backlog (McpGithubBoard, api-platform-mcp#170).
 *
 * Every AI (the company's attendance AI included) reaches GitHub only through these tools.
 */
class McpGithubTools implements McpToolProviderInterface
{
    public const ISSUES = 'github_issues';
    public const ISSUE = 'github_issue';
    public const PULLS = 'github_pull_requests';
    public const CREATE = 'github_create_issue';
    public const COMMENT = 'github_comment_issue';
    public const MANAGER_CREATE = 'ticket_manager_create_task';
    public const DEFAULT_REPO = 'app-community';
    public const CONFIRM_RULE = 'If the user himself asked for it (his own message says what to create), that request IS the '
        . 'confirmation: call with confirm=true right away. Ask first only when you are the one proposing it. Call it once '
        . 'per item and never say it was done without an OK result.';

    /** @var callable(string, string, array<string, mixed>): array{status: int, body: array<mixed>} */
    private $http;

    public function __construct(
        private readonly PeopleRoleService $roles,
        private readonly ?McpTicketManager $ticketManager = null,
        ?callable $http = null,
    ) {
        $this->http = $http ?? McpGithubClient::request(...);
    }

    public function definitions(bool $writeEnabled): array
    {
        if (!$this->superAdmin()) {
            return [];
        }
        $tools = [];
        $manager = $this->manager();
        if ($writeEnabled && $manager !== null && $manager['manager'] !== 'github') {
            $tools[] = self::tool(self::MANAGER_CREATE, 'Super admin only: open a task in ' . McpTicketManager::label($manager['manager'])
                . ', the ticket manager configured for the AI, to fix or improve the system. ' . self::CONFIRM_RULE . ' Answer with the task link.', [
                'title' => ['type' => 'string'],
                'body' => ['type' => 'string', 'description' => 'What happens, steps to reproduce, expected behavior. Use real line breaks.'],
                'confirm' => ['type' => 'boolean'],
            ], ['title', 'body', 'confirm']);
        }
        if (!McpGithubClient::enabled()) {
            return $tools;
        }
        $repo = ['type' => 'string', 'description' => 'A ControleOnline repository, e.g. app-community, api-community, api-platform-*, ui-*, lave-go.'];
        $tools[] = self::tool(self::ISSUES, 'Super admin only: count and list the GitHub issues of ControleOnline (open by default). '
            . 'Without a repository it searches the whole organization. Returns the total and the most recent ones.', [
            'repository' => $repo,
            'state' => ['type' => 'string', 'enum' => ['open', 'closed']],
            'query' => ['type' => 'string', 'description' => 'Optional words to search in title/body.'],
            'label' => ['type' => 'string'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
        ]);
        $tools[] = self::tool(self::ISSUE, 'Super admin only: one GitHub issue (or pull request) with its description and latest comments.', [
            'repository' => $repo,
            'number' => ['type' => 'integer', 'minimum' => 1],
        ], ['repository', 'number']);
        $tools[] = self::tool(self::PULLS, 'Super admin only: GitHub pull requests of ControleOnline. With repository and number, one PR '
            . '(state, merged, draft, branches, mergeable); otherwise a search (open by default, whole organization without repository).', [
            'repository' => $repo,
            'number' => ['type' => 'integer', 'minimum' => 1],
            'state' => ['type' => 'string', 'enum' => ['open', 'closed', 'merged']],
            'query' => ['type' => 'string'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
        ]);
        if ($writeEnabled && ($manager === null || $manager['manager'] === 'github')) {
            $tools[] = self::tool(self::CREATE, 'Super admin only: open an issue in a ControleOnline GitHub repository (default '
                . ($manager !== null ? 'the configured repository' : self::DEFAULT_REPO) . '). ' . self::CONFIRM_RULE . ' Answer with the issue link.', [
                'repository' => $repo,
                'title' => ['type' => 'string'],
                'body' => ['type' => 'string', 'description' => 'What happens, steps to reproduce, expected behavior. Use real line breaks.'],
                'confirm' => ['type' => 'boolean'],
            ], ['title', 'body', 'confirm']);
        }
        if ($writeEnabled) {
            $tools[] = self::tool(self::COMMENT, 'Super admin only: comment on a GitHub issue or pull request of ControleOnline. ' . self::CONFIRM_RULE, [
                'repository' => $repo,
                'number' => ['type' => 'integer', 'minimum' => 1],
                'body' => ['type' => 'string'],
                'confirm' => ['type' => 'boolean'],
            ], ['repository', 'number', 'body', 'confirm']);
        }

        return $tools;
    }

    public function call(string $name, array $arguments, bool $writeEnabled): mixed
    {
        if (!$this->superAdmin()) {
            throw new \InvalidArgumentException('Only the platform super admin may use the GitHub tools.');
        }
        if (in_array($name, [self::CREATE, self::COMMENT, self::MANAGER_CREATE], true) && !$writeEnabled) {
            throw new \InvalidArgumentException('Write operations are disabled.');
        }
        if ($name === self::MANAGER_CREATE) {
            return $this->createInManager($arguments);
        }
        if (!McpGithubClient::enabled()) {
            throw new \InvalidArgumentException('GitHub is not configured on this server.');
        }

        return match ($name) {
            self::ISSUES => $this->issues($arguments),
            self::ISSUE => $this->issue($arguments),
            self::PULLS => $this->pulls($arguments),
            self::CREATE => $this->create($arguments),
            self::COMMENT => $this->comment($arguments),
            default => throw new \InvalidArgumentException("Unknown tool: {$name}"),
        };
    }

    /** @param array<string, mixed> $args */
    private function issues(array $args): array
    {
        $repo = self::repo($args, false);
        $state = ($args['state'] ?? 'open') === 'closed' ? 'closed' : 'open';

        return ['state' => $state] + $this->search(['is:issue', 'is:' . $state], $repo, $args);
    }

    /** @param array<string, mixed> $args */
    private function pulls(array $args): array
    {
        $repo = self::repo($args, false);
        $number = (int) ($args['number'] ?? 0);
        if ($number > 0) {
            if ($repo === null) {
                throw new \InvalidArgumentException('repository is required with number.');
            }
            $pr = $this->get('/repos/' . McpGithubClient::ORG . "/{$repo}/pulls/{$number}");

            return array_filter([
                'number' => $pr['number'] ?? null,
                'title' => $pr['title'] ?? null,
                'state' => $pr['state'] ?? null,
                'merged' => $pr['merged'] ?? null,
                'draft' => $pr['draft'] ?? null,
                'mergeable_state' => $pr['mergeable_state'] ?? null,
                'head' => $pr['head']['ref'] ?? null,
                'base' => $pr['base']['ref'] ?? null,
                'author' => $pr['user']['login'] ?? null,
                'updated' => $pr['updated_at'] ?? null,
                'merged_at' => $pr['merged_at'] ?? null,
                'body' => isset($pr['body']) ? mb_substr((string) $pr['body'], 0, 1500) : null,
                'link' => $pr['html_url'] ?? null,
            ], static fn ($v) => $v !== null && $v !== '');
        }
        $state = in_array($args['state'] ?? 'open', ['closed', 'merged'], true) ? (string) $args['state'] : 'open';
        $terms = ['is:pr', $state === 'merged' ? 'is:merged' : 'is:' . $state];

        return ['state' => $state] + $this->search($terms, $repo, $args);
    }

    /**
     * @param list<string> $terms
     * @param array<string, mixed> $args
     */
    private function search(array $terms, ?string $repo, array $args): array
    {
        $terms[] = $repo !== null ? 'repo:' . McpGithubClient::ORG . '/' . $repo : 'org:' . McpGithubClient::ORG;
        $label = trim(str_replace('"', '', (string) ($args['label'] ?? '')));
        if ($label !== '') {
            $terms[] = 'label:"' . $label . '"';
        }
        $words = trim(str_replace(['"', ':'], ' ', (string) ($args['query'] ?? '')));
        if ($words !== '') {
            $terms[] = $words;
        }
        $limit = max(1, min(20, (int) ($args['limit'] ?? 10)));
        $body = $this->get('/search/issues?' . http_build_query(['q' => implode(' ', $terms), 'sort' => 'updated', 'order' => 'desc', 'per_page' => $limit]));
        $items = [];
        foreach ((array) ($body['items'] ?? []) as $i) {
            $items[] = [
                'number' => $i['number'] ?? null,
                'title' => $i['title'] ?? null,
                'repository' => basename((string) ($i['repository_url'] ?? '')),
                'updated' => $i['updated_at'] ?? null,
                'link' => $i['html_url'] ?? null,
            ];
        }

        return ['total' => (int) ($body['total_count'] ?? 0), 'latest' => $items];
    }

    /** @param array<string, mixed> $args */
    private function issue(array $args): array
    {
        $repo = self::repo($args, true);
        $number = self::number($args);
        $issue = $this->get('/repos/' . McpGithubClient::ORG . "/{$repo}/issues/{$number}");
        $comments = $this->get('/repos/' . McpGithubClient::ORG . "/{$repo}/issues/{$number}/comments?per_page=100");

        return [
            'number' => $issue['number'] ?? $number,
            'title' => $issue['title'] ?? null,
            'state' => $issue['state'] ?? null,
            'pull_request' => isset($issue['pull_request']),
            'author' => $issue['user']['login'] ?? null,
            'labels' => array_values(array_map(static fn ($l) => is_array($l) ? ($l['name'] ?? '') : (string) $l, (array) ($issue['labels'] ?? []))),
            'updated' => $issue['updated_at'] ?? null,
            'body' => mb_substr((string) ($issue['body'] ?? ''), 0, 2000),
            'latest_comments' => array_map(static fn (array $c) => [
                'at' => $c['created_at'] ?? null,
                'by' => $c['user']['login'] ?? null,
                'text' => mb_substr((string) ($c['body'] ?? ''), 0, 800),
            ], array_slice(array_values(array_filter($comments, 'is_array')), -5)),
            'link' => $issue['html_url'] ?? null,
        ];
    }

    /** @param array<string, mixed> $args */
    private function create(array $args): string
    {
        $manager = $this->manager();
        if ($manager !== null && $manager['manager'] === 'github') {
            return $this->createInManager($args, $manager);
        }
        $repo = self::repo($args, false) ?? self::DEFAULT_REPO;
        $title = trim((string) ($args['title'] ?? ''));
        $body = McpChatAdminTools::realLineBreaks(trim((string) ($args['body'] ?? '')));
        if ($title === '' || $body === '') {
            throw new \InvalidArgumentException('title and body are required.');
        }
        if (($args['confirm'] ?? false) !== true) {
            return "NOT CREATED. If the user asked for it himself, call again now with confirm=true; otherwise confirm with him first: {$repo}, \"{$title}\".";
        }
        // app-community#1816: the same issue was created twice in a row; an open one with this title from the last 24 h is returned.
        $existing = $this->recentIssue($repo, $title);
        if ($existing !== null) {
            return 'ALREADY EXISTS (not created again): issue #' . $existing['number'] . ': ' . $existing['html_url'];
        }
        $response = ($this->http)('POST', '/repos/' . McpGithubClient::ORG . "/{$repo}/issues", ['title' => mb_substr($title, 0, 200), 'body' => $body . $this->signature()]);
        if ($response['status'] !== 201 || empty($response['body']['number'])) {
            throw new \RuntimeException('GitHub did not create the issue (HTTP ' . $response['status'] . ').');
        }

        $created = 'OK: issue #' . $response['body']['number'] . ' created: ' . ($response['body']['html_url'] ?? '');
        // api-platform-mcp#170: the issue must reach the delivery board; a board failure is reported, the issue is kept.
        $boardError = (new McpGithubBoard($this->http))->addToBacklog((string) ($response['body']['node_id'] ?? ''));
        if ($boardError !== null) {
            return $created . '. WARNING: the issue was NOT added to the board "' . McpGithubBoard::PROJECT_TITLE . '" ('
                . $boardError . ') Tell the user it must be added to the board by hand.';
        }

        return $created . '. Added to the board "' . McpGithubBoard::PROJECT_TITLE . '" in ' . McpGithubBoard::STATUS . '.';
    }

    /** @param array<string, mixed> $args */
    private function comment(array $args): string
    {
        $repo = self::repo($args, true);
        $number = self::number($args);
        $body = McpChatAdminTools::realLineBreaks(trim((string) ($args['body'] ?? '')));
        if ($body === '') {
            throw new \InvalidArgumentException('body is required.');
        }
        if (($args['confirm'] ?? false) !== true) {
            return "NOT SENT. Confirm with the user first: comment on {$repo}#{$number}. Then call again with confirm=true.";
        }
        $response = ($this->http)('POST', '/repos/' . McpGithubClient::ORG . "/{$repo}/issues/{$number}/comments", ['body' => $body . $this->signature()]);
        if ($response['status'] !== 201) {
            throw new \RuntimeException('GitHub did not add the comment (HTTP ' . $response['status'] . ').');
        }

        return 'OK: comment added to ' . $repo . '#' . $number . ': ' . ($response['body']['html_url'] ?? '');
    }

    /**
     * @param array<string, mixed> $args
     * @param array{manager: string, settings: array<string, string>}|null $target
     */
    private function createInManager(array $args, ?array $target = null): string
    {
        $target ??= $this->manager();
        if ($target === null || $this->ticketManager === null) {
            throw new \InvalidArgumentException('No ticket manager is configured for the AI.');
        }
        $label = McpTicketManager::label($target['manager']);
        $title = trim((string) ($args['title'] ?? ''));
        $body = McpChatAdminTools::realLineBreaks(trim((string) ($args['body'] ?? '')));
        if ($title === '' || $body === '') {
            throw new \InvalidArgumentException('title and body are required.');
        }
        if (($args['confirm'] ?? false) !== true) {
            return "NOT CREATED. If the user asked for it himself, call again now with confirm=true; otherwise confirm with him first: {$label}, \"{$title}\".";
        }
        $repository = $target['manager'] === 'github' ? (self::repo($args, false)) : null;
        $created = $this->ticketManager->create($target, $title, $body . $this->signature(), $repository);

        return "OK: task {$created['id']} created in {$label}: {$created['url']}";
    }

    /** @return array{number: int, html_url: string}|null */
    private function recentIssue(string $repo, string $title): ?array
    {
        $since = gmdate('Y-m-d\\TH:i:s\\Z', time() - 86400);
        $response = ($this->http)('GET', '/repos/' . McpGithubClient::ORG . "/{$repo}/issues?" . http_build_query(
            ['state' => 'open', 'sort' => 'created', 'direction' => 'desc', 'since' => $since, 'per_page' => 30]), []);
        $wanted = mb_strtolower(trim(mb_substr($title, 0, 200)));
        foreach ($response['status'] === 200 ? $response['body'] : [] as $issue) {
            if (is_array($issue) && !isset($issue['pull_request']) && ($issue['created_at'] ?? '') >= $since
                && mb_strtolower(trim((string) ($issue['title'] ?? ''))) === $wanted) {
                return ['number' => (int) $issue['number'], 'html_url' => (string) ($issue['html_url'] ?? '')];
            }
        }

        return null;
    }

    /** @return array<mixed> */
    private function get(string $path): array
    {
        $response = ($this->http)('GET', $path, []);
        if ($response['status'] === 404) {
            throw new \InvalidArgumentException('Not found on GitHub.');
        }
        if ($response['status'] !== 200) {
            throw new \RuntimeException('GitHub did not answer (HTTP ' . $response['status'] . ').');
        }

        return $response['body'];
    }

    /** Ticket manager chosen by the main company (app-community#1819); null = platform GitHub. */
    private function manager(): ?array
    {
        return $this->ticketManager?->configured($this->roles->getMainCompany());
    }

    private function superAdmin(): bool
    {
        $people = $this->roles->getCurrentPeople();

        return $people instanceof People && $this->roles->isSuperAdmin($people);
    }

    private function signature(): string
    {
        return sprintf("\n\n---\nAberta por %s pelo MCP da Controle Online (IA).", (string) $this->roles->getCurrentPeople()?->getName());
    }

    /** @param array<string, mixed> $args */
    private static function repo(array $args, bool $required): ?string
    {
        $repo = trim((string) ($args['repository'] ?? ''));
        if ($repo === '') {
            if ($required) {
                throw new \InvalidArgumentException('repository is required.');
            }

            return null;
        }
        if (!McpGithubClient::allowedRepository($repo)) {
            throw new \InvalidArgumentException('Repository name invalid: use the name of a ControleOnline repository, e.g. app-community.');
        }

        return $repo;
    }

    /** @param array<string, mixed> $args */
    private static function number(array $args): int
    {
        $number = (int) ($args['number'] ?? 0);
        if ($number < 1) {
            throw new \InvalidArgumentException('number is required.');
        }

        return $number;
    }

    /**
     * @param array<string, mixed> $properties
     * @param list<string> $required
     */
    private static function tool(string $name, string $description, array $properties, array $required = []): array
    {
        $schema = ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return ['name' => $name, 'description' => $description, 'inputSchema' => $schema];
    }
}
