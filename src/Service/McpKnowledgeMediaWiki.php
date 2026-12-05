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
    /** Article path of the wiki ("/wiki/$1"); '' = classic index.php?title=, null = not asked yet. */
    private ?string $articlePath = null;
    /** @var list<string> categories (without prefix) the source is limited to; empty = the whole wiki */
    private array $categories;

    /** @param callable(string, string, array<string, mixed>): array{status: int, body: mixed} $http */
    public function __construct(
        private $http,
        private readonly string $url,
        private readonly string $user = '',
        private readonly string $password = '',
        array $categories = [],
    ) {
        $this->categories = array_values(array_filter(array_map(
            static fn ($c): string => trim((string) preg_replace('/^(Category|Categoria):/i', '', (string) $c)),
            $categories,
        )));
    }

    public function search(string $query, int $limit): array
    {
        $params = ['action' => 'query', 'list' => 'search', 'srsearch' => $query, 'srlimit' => $limit,
            'srprop' => 'snippet|timestamp', 'srwhat' => 'text'];
        $hits = (array) ($this->api('GET', $params)['query']['search'] ?? []);
        if ($hits === []) {
            $hits = (array) ($this->api('GET', ['srwhat' => 'title'] + $params)['query']['search'] ?? []);
        }
        $hits = array_values(array_filter($hits, 'is_array'));
        $allowed = $this->allowedTitles(array_map(static fn (array $h): string => (string) ($h['title'] ?? ''), $hits));
        $out = [];
        foreach ($hits as $hit) {
            $title = (string) ($hit['title'] ?? '');
            if (!in_array($title, $allowed, true)) {
                continue;
            }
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
        if ($this->allowedTitles([$title]) === []) {
            return null;
        }

        return ['id' => $title, 'title' => $title, 'url' => $this->pageUrl($title), 'updated_at' => $revision['timestamp'] ?? null,
            'text' => mb_substr((string) ($revision['slots']['main']['content'] ?? $revision['content'] ?? ''), 0, self::MAX_TEXT)];
    }

    public function options(): array
    {
        $out = [];
        $continue = [];
        do {
            $body = $this->api('GET', ['action' => 'query', 'list' => 'allcategories', 'aclimit' => 500] + $continue);
            foreach ((array) ($body['query']['allcategories'] ?? []) as $category) {
                $name = (string) ($category['*'] ?? $category['category'] ?? '');
                if ($name !== '') {
                    $out[] = ['value' => $name, 'label' => $name];
                }
            }
            $continue = is_array($body['continue'] ?? null) ? $body['continue'] : [];
        } while ($continue !== [] && count($out) < 2000);

        return $out;
    }

    /**
     * Titles that belong to one of the configured categories (all of them when there is no filter).
     *
     * @param list<string> $titles
     * @return list<string>
     */
    private function allowedTitles(array $titles): array
    {
        $titles = array_values(array_filter($titles));
        if ($this->categories === [] || $titles === []) {
            return $titles;
        }
        $body = $this->api('GET', ['action' => 'query', 'prop' => 'categories', 'titles' => implode('|', array_slice($titles, 0, 50)),
            'clcategories' => implode('|', array_map(static fn (string $c): string => 'Category:' . $c, $this->categories)), 'cllimit' => 'max']);
        $allowed = [];
        foreach ((array) ($body['query']['pages'] ?? []) as $page) {
            if (is_array($page) && !empty($page['categories'])) {
                $allowed[] = (string) ($page['title'] ?? '');
            }
        }

        return $allowed;
    }

    /**
     * Public link of a page; always https, even when the wiki reports an http server. Uses the wiki's own
     * article path (friendly URLs such as /wiki/Page); without it, the classic /index.php?title=Page.
     */
    public function pageUrl(string $title): string
    {
        $host = (string) (parse_url($this->apiUrl(), PHP_URL_HOST) ?: '');
        $page = rawurlencode(str_replace(' ', '_', $title));
        $path = $this->articlePath();
        if ($path !== null) {
            // Like MediaWiki's own links: subpages and namespaces keep "/" and ":".
            return 'https://' . $host . str_replace('$1', str_replace(['%2F', '%3A'], ['/', ':'], $page), $path);
        }

        return 'https://' . $host . '/index.php?title=' . $page;
    }

    /** Article path reported by the wiki (siteinfo), asked once; null when unknown or not a local path. */
    private function articlePath(): ?string
    {
        if ($this->articlePath === null) {
            try {
                $path = (string) ($this->api('GET', ['action' => 'query', 'meta' => 'siteinfo', 'siprop' => 'general'])['query']['general']['articlepath'] ?? '');
            } catch (\Throwable) {
                $path = '';
            }
            $valid = str_starts_with($path, '/') && !str_starts_with($path, '//') && substr_count($path, '$1') === 1;
            $this->articlePath = $valid ? $path : '';
        }

        return $this->articlePath !== '' ? $this->articlePath : null;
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
