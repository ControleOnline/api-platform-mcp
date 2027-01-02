<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * Same treatment for every issue the AI opens in the ControleOnline GitHub (api-platform-mcp#170): the chat tools
 * (github_create_issue, ticket_manager_create_task with a ControleOnline GitHub) and the weekly review
 * (McpHandoffReviewRoutine). Jira, Trello, Notion and GitHub of another owner never pass here.
 *
 * - created once: an open issue with the same title from the last 24 h is reused (app-community#1816);
 * - assigned to ASSIGNEE;
 * - on the Project 1 "Controle Online" board in Backlog (McpGithubBoard).
 *
 * publish() never throws: the issue already exists, so each failed step comes back as a problem to report. It is
 * idempotent (the assignee and addProjectV2ItemById do not duplicate), so running the same creation again reuses the
 * issue and recovers the missing assignee or board link.
 */
final class McpGithubIssuePublisher
{
    public const ASSIGNEE = 'gitleandrohub';
    private const WINDOW = 86400;

    /** @var callable(string, string, array<string, mixed>): array{status: int, body: array<mixed>} */
    private $http;

    /** @param callable|null $http same contract as McpGithubClient::request (platform token) */
    public function __construct(?callable $http = null)
    {
        $this->http = $http ?? McpGithubClient::request(...);
    }

    public const NO_TOKEN = 'not assigned nor added to the board: the platform GitHub token (GITHUB_ISSUES_TOKEN) is not configured';

    /**
     * Repository when the ticket manager (app-community#1819) is a GitHub of the ControleOnline organization; null for
     * Jira, Trello, Notion or GitHub of another owner, which keep their own flow.
     *
     * @param array{manager: string, settings: array<string, string>} $target from McpTicketManager::configured()
     */
    public static function organizationRepository(array $target, ?string $repository = null): ?string
    {
        if ($target['manager'] !== 'github' || strcasecmp(trim($target['settings']['OWNER'] ?? ''), McpGithubClient::ORG) !== 0) {
            return null;
        }
        $repo = trim((string) $repository) ?: trim($target['settings']['REPO'] ?? '');

        return McpGithubClient::allowedRepository($repo) ? $repo : null;
    }

    /**
     * Open issue of the repository with this title created in the last 24 h.
     *
     * @return array<string, mixed>|null the GitHub issue (number, html_url, node_id, assignees)
     */
    public function recent(string $repo, string $title): ?array
    {
        $since = gmdate('Y-m-d\\TH:i:s\\Z', time() - self::WINDOW);
        $response = ($this->http)('GET', '/repos/' . McpGithubClient::ORG . "/{$repo}/issues?" . http_build_query(
            ['state' => 'open', 'sort' => 'created', 'direction' => 'desc', 'since' => $since, 'per_page' => 30]), []);
        $wanted = mb_strtolower(trim(mb_substr($title, 0, 200)));
        foreach ($response['status'] === 200 ? $response['body'] : [] as $issue) {
            if (is_array($issue) && !isset($issue['pull_request']) && ($issue['created_at'] ?? '') >= $since
                && mb_strtolower(trim((string) ($issue['title'] ?? ''))) === $wanted) {
                return $issue;
            }
        }

        return null;
    }

    /**
     * Reuses the recent issue with this title or creates it, then publishes it.
     *
     * @param callable(): array<string, mixed> $create creates the issue and returns it (number, html_url, node_id); throws on failure
     * @return array{issue: array<string, mixed>, created: bool, problems: list<string>}
     */
    public function open(string $repo, string $title, callable $create): array
    {
        $existing = $this->recent($repo, $title);
        $issue = $existing ?? $create();

        return ['issue' => $issue, 'created' => $existing === null, 'problems' => $this->publish($repo, $issue)];
    }

    /**
     * Assignee + board for an issue that already exists.
     *
     * @param array<string, mixed> $issue GitHub issue (number, node_id, assignees)
     * @return list<string> what failed; empty = assigned and on the board in Backlog
     */
    public function publish(string $repo, array $issue): array
    {
        $problems = [];
        $assignee = $this->assign($repo, $issue);
        if ($assignee !== null) {
            $problems[] = $assignee;
        }
        $board = (new McpGithubBoard($this->http))->addToBacklog((string) ($issue['node_id'] ?? ''));
        if ($board !== null) {
            $problems[] = 'not added to the board "' . McpGithubBoard::PROJECT_TITLE . '" in ' . McpGithubBoard::STATUS . ': ' . $board;
        }

        return $problems;
    }

    /** Text for the AI / the routine result: what is missing and how to recover it. */
    public static function report(array $problems): string
    {
        if ($problems === []) {
            return 'Assigned to ' . self::ASSIGNEE . ' and added to the board "' . McpGithubBoard::PROJECT_TITLE . '" in ' . McpGithubBoard::STATUS . '.';
        }

        return 'WARNING: the issue was kept, but ' . implode('; ', $problems) . '. Tell the user. Running the same creation '
            . 'again (same title) reuses this issue and retries what failed.';
    }

    /** @param array<string, mixed> $issue */
    private function assign(string $repo, array $issue): ?string
    {
        if (self::hasAssignee($issue)) {
            return null;
        }
        $number = (int) ($issue['number'] ?? 0);
        if ($number < 1) {
            return 'not assigned to ' . self::ASSIGNEE . ': GitHub did not return the issue number';
        }
        $response = ($this->http)('POST', '/repos/' . McpGithubClient::ORG . "/{$repo}/issues/{$number}/assignees", ['assignees' => [self::ASSIGNEE]]);
        // GitHub answers 201 even when it silently drops a login without access: check the assignees it returned.
        if ($response['status'] !== 201 || !self::hasAssignee($response['body'])) {
            return 'not assigned to ' . self::ASSIGNEE . ' (HTTP ' . $response['status'] . ')';
        }

        return null;
    }

    /** @param array<mixed> $issue */
    private static function hasAssignee(array $issue): bool
    {
        foreach ((array) ($issue['assignees'] ?? []) as $user) {
            if (is_array($user) && strcasecmp((string) ($user['login'] ?? ''), self::ASSIGNEE) === 0) {
                return true;
            }
        }

        return false;
    }
}
