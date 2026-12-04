<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * MediaWiki source of a company's knowledge base (app-community#1805). Anonymous unless the company gave an
 * account (a bot password: Special:BotPasswords); the password never leaves the server.
 */
class McpKnowledgeMediaWiki implements McpKnowledgeSourceClient
{
    private const MAX_TEXT = 60000;

    private bool $loggedIn = false;

    /** @param callable(string, string, array<string, mixed>): array{status: int, body: mixed} $http */
    public function __construct(
        private $http,
        private readonly string $url,
        private readonly string $user = '',
        private readonly string $password = '',
    ) {
    }

    public function search(string $query, int $limit): array
    {
        $params = ['action' => 'query', 'list' => 'search', 'srsearch' => $query, 'srlimit' => $limit,
            'srprop' => 'snippet|timestamp', 'srwhat' => 'text'];
        $hits = (array) ($this->api('GET', $params)['query']['search'] ?? []);
        if ($hits === []) {
            $hits = (array) ($this->api('GET', ['srwhat' => 'title'] + $params)['query']['search'] ?? []);
        }
        $out = [];
        foreach (array_filter($hits, 'is_array') as $hit) {
            $title = (string) ($hit['title'] ?? '');
            $out[] = ['id' => $title, 'title' => $title, 'url' => $this->pageUrl($title),
                'snippet' => McpKnowledgeBase::plain((string) ($hit['snippet'] ?? ''), 300)];
        }

        return $out;
    }

    public function get(string $id): ?array
    {
        $body = $this->api('GET', ['action' => 'query', 'prop' => 'revisions', 'titles' => $id,
            'rvprop' => 'content|timestamp', 'rvslots' => 'main', 'redirects' => 1]);
        $page = array_values((array) ($body['query']['pages'] ?? []))[0] ?? [];
        if (!is_array($page) || isset($page['missing']) || !isset($page['revisions'][0])) {
            return null;
        }
        $revision = $page['revisions'][0];
        $title = (string) ($page['title'] ?? $id);

        return ['id' => $title, 'title' => $title, 'url' => $this->pageUrl($title), 'updated_at' => $revision['timestamp'] ?? null,
            'text' => mb_substr((string) ($revision['slots']['main']['content'] ?? $revision['content'] ?? ''), 0, self::MAX_TEXT)];
    }

    /** Public link of a page; always https, even when the wiki reports an http server. */
    public function pageUrl(string $title): string
    {
        $host = (string) (parse_url($this->apiUrl(), PHP_URL_HOST) ?: '');

        return 'https://' . $host . '/index.php?title=' . rawurlencode(str_replace(' ', '_', $title));
    }

    private function apiUrl(): string
    {
        $url = rtrim(trim($this->url), '/');

        return str_ends_with($url, '.php') ? $url : $url . '/api.php';
    }

    /**
     * @param array<string, scalar> $params
     * @return array<string, mixed>
     */
    private function api(string $method, array $params): array
    {
        if ($this->user !== '' && $this->password !== '' && !$this->loggedIn) {
            $this->login();
        }

        return $this->call($method, $params);
    }

    /**
     * @param array<string, scalar> $params
     * @return array<string, mixed>
     */
    private function call(string $method, array $params): array
    {
        $params += ['format' => 'json', 'formatversion' => 1];
        $response = ($this->http)($method, $this->apiUrl(), $method === 'GET' ? ['query' => $params] : ['form_params' => $params]);
        $body = is_array($response['body'] ?? null) ? $response['body'] : [];
        if (($response['status'] ?? 0) !== 200 || isset($body['error'])) {
            throw new \RuntimeException('MediaWiki unavailable (HTTP ' . (int) ($response['status'] ?? 0) . ')');
        }

        return $body;
    }

    private function login(): void
    {
        $token = (string) ($this->call('GET', ['action' => 'query', 'meta' => 'tokens', 'type' => 'login'])['query']['tokens']['logintoken'] ?? '');
        $result = $this->call('POST', ['action' => 'login', 'lgname' => $this->user, 'lgpassword' => $this->password,
            'lgtoken' => $token])['login']['result'] ?? '';
        if ($result !== 'Success') {
            throw new \RuntimeException('MediaWiki login failed');
        }
        $this->loggedIn = true;
    }
}
