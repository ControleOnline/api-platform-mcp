<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

/**
 * In-memory GitHub of the ControleOnline organization for the issue tests (api-platform-mcp#170): issues, assignees and
 * the Project 1 board (GraphQL). Same contract as McpGithubClient::request; ticketManagerHttp() serves McpTicketManager.
 * No real issue is ever created.
 */
final class FakeGithub
{
    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
    public array $calls = [];

    /** @var list<array<string, mixed>> open issues, newest first */
    public array $issues = [];

    public bool $boardFails = false;
    public bool $dropsAssignee = false;
    public bool $backlogMissing = false;
    private int $next = 1900;

    /** @return array{status: int, body: array<mixed>} */
    public function __invoke(string $method, string $path, array $payload = []): array
    {
        $this->calls[] = [$method, $path, $payload];
        if ($path === '/graphql') {
            return $this->graphql($payload);
        }
        if ($method === 'GET' && preg_match('#^/repos/ControleOnline/[^/]+/issues\?#', $path) === 1) {
            return ['status' => 200, 'body' => $this->issues];
        }
        if ($method === 'POST' && preg_match('#^/repos/ControleOnline/([^/]+)/issues$#', $path, $m) === 1) {
            $number = $this->next++;
            $issue = ['number' => $number, 'node_id' => 'I_' . $number, 'title' => (string) ($payload['title'] ?? ''), 'assignees' => [],
                'html_url' => "https://github.com/ControleOnline/{$m[1]}/issues/{$number}", 'created_at' => gmdate('Y-m-d\TH:i:s\Z')];
            array_unshift($this->issues, $issue);

            return ['status' => 201, 'body' => $issue];
        }
        if ($method === 'POST' && preg_match('#/issues/(\d+)/assignees$#', $path, $m) === 1) {
            foreach ($this->issues as $i => $issue) {
                if ($issue['number'] === (int) $m[1]) {
                    if (!$this->dropsAssignee) {
                        $this->issues[$i]['assignees'] = array_map(static fn ($login) => ['login' => $login], (array) $payload['assignees']);
                    }

                    return ['status' => 201, 'body' => $this->issues[$i]];
                }
            }
        }

        return ['status' => 404, 'body' => []];
    }

    /** McpTicketManager HTTP (full URL + Guzzle options) backed by the same issues. */
    public function ticketManagerHttp(): callable
    {
        return fn (string $method, string $url, array $options): array => $this(
            $method, (string) preg_replace('#^https://api\.github\.com#', '', $url), (array) ($options['json'] ?? []));
    }

    public function count(string $method, string $pathPattern): int
    {
        return count(array_filter($this->calls, static fn (array $c): bool => $c[0] === $method && preg_match($pathPattern, $c[1]) === 1));
    }

    /** @return list<array<string, mixed>> GraphQL payloads sent */
    public function graphqlCalls(): array
    {
        return array_values(array_map(static fn (array $c) => $c[2], array_filter($this->calls, static fn (array $c) => $c[1] === '/graphql')));
    }

    /** @return array{status: int, body: array<mixed>} */
    private function graphql(array $payload): array
    {
        if ($this->boardFails) {
            return ['status' => 200, 'body' => ['data' => null, 'errors' => [['message' => 'Resource not accessible by integration']]]];
        }
        $query = (string) ($payload['query'] ?? '');
        $options = [['id' => 'O_READY', 'name' => 'Ready']];
        if (!$this->backlogMissing) {
            $options[] = ['id' => 'O_BACKLOG', 'name' => 'Backlog'];
        }

        return ['status' => 200, 'body' => ['data' => match (true) {
            str_contains($query, 'addProjectV2ItemById') => ['addProjectV2ItemById' => ['item' => ['id' => 'PVTI_' . ($payload['variables']['content'] ?? '')]]],
            str_contains($query, 'updateProjectV2ItemFieldValue') => ['updateProjectV2ItemFieldValue' => ['projectV2Item' => ['id' => $payload['variables']['item'] ?? '']]],
            default => ['organization' => ['projectV2' => ['id' => 'PVT_1', 'field' => ['id' => 'F_STATUS', 'options' => $options]]]],
        }]];
    }
}
