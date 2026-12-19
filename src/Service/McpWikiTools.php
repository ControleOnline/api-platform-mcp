<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Gateway from the MCP to the Controle Online MediaWiki (app-community#1805). Callers read and write the wiki
 * through these tools and never receive the MediaWiki credential. Server-only settings:
 * MEDIAWIKI_API_URL (https only; default https://wiki.controleonline.com/api.php), MEDIAWIKI_USER and
 * MEDIAWIKI_PASSWORD (a bot password of a dedicated wiki account, Special:BotPasswords).
 *
 * McpServerService exposes the tools only to the platform super admin, and the write tool only when the
 * MCP is not read-only. TLS is always verified: an invalid wiki certificate makes the gateway unavailable.
 */
class McpWikiTools
{
    public const SEARCH = 'wiki_search';
    public const GET = 'wiki_get_page';
    public const LIST = 'wiki_list_pages';
    public const EDIT = 'wiki_edit_page';
    public const READ_NAMES = [self::SEARCH, self::GET, self::LIST];
    public const WRITE_NAMES = [self::EDIT];
    public const NAMES = [...self::READ_NAMES, ...self::WRITE_NAMES];

    private const DEFAULT_API_URL = 'https://wiki.controleonline.com/api.php';
    private const MAX_TEXT = 100000;
    private const MAX_LIMIT = 50;
    private const SUMMARY_PREFIX = '[MCP] ';

    /** @var callable(string, string, array<string, scalar>): array{status: int, body: mixed} */
    private $http;
    private bool $loggedIn = false;
    private ?CookieJar $cookies = null;
    private ?ClientInterface $client = null;

    /**
     * @param (callable(string, string, array<string, scalar>): array{status: int, body: mixed})|null $http
     *        (method, url, params) transport; tests inject a fake, production uses Guzzle.
     */
    public function __construct(?callable $http = null)
    {
        $this->http = $http ?? $this->request(...);
    }

    public static function enabled(): bool
    {
        return self::env('MEDIAWIKI_USER') !== '' && self::env('MEDIAWIKI_PASSWORD') !== '';
    }

    /** @return list<array<string, mixed>> */
    public static function definitions(bool $includeWrite = true): array
    {
        $title = ['type' => 'string', 'minLength' => 1, 'description' => 'Exact page title, e.g. "Manager/Pedidos".'];
        $limit = ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT];
        $tools = [
            [
                'name' => self::SEARCH,
                'description' => 'Searches the Controle Online wiki (MediaWiki) by text and returns matching pages with a snippet. '
                    . 'Use it before writing, to find the page that already covers the subject.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string', 'minLength' => 1],
                    'limit' => $limit,
                ], 'required' => ['query'], 'additionalProperties' => false],
            ],
            [
                'name' => self::GET,
                'description' => 'Reads one wiki page: its wikitext, current revision id and timestamp, and categories. '
                    . 'Keep revision_id: wiki_edit_page needs it as base_revision_id to change the page.',
                'inputSchema' => ['type' => 'object', 'properties' => ['title' => $title],
                    'required' => ['title'], 'additionalProperties' => false],
            ],
            [
                'name' => self::LIST,
                'description' => 'Lists wiki page titles by title prefix or by category (give exactly one of them).',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'prefix' => ['type' => 'string', 'description' => 'Title prefix, e.g. "Manager/".'],
                    'category' => ['type' => 'string', 'description' => 'Category name, with or without the "Categoria:" prefix.'],
                    'limit' => $limit,
                ], 'additionalProperties' => false],
            ],
        ];
        if ($includeWrite) {
            $tools[] = [
                'name' => self::EDIT,
                'description' => 'Creates or replaces a wiki page with the given wikitext. To change an existing page, '
                    . 'base_revision_id (the revision_id read with wiki_get_page) is required: the edit is refused if the '
                    . 'page changed since then. Without base_revision_id the page is only created, never overwritten.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'title' => $title,
                    'text' => ['type' => 'string', 'minLength' => 1, 'description' => 'Full page wikitext.'],
                    'summary' => ['type' => 'string', 'minLength' => 1, 'description' => 'Edit summary shown in the page history.'],
                    'base_revision_id' => ['type' => 'integer', 'minimum' => 1],
                ], 'required' => ['title', 'text', 'summary'], 'additionalProperties' => false],
            ];
        }

        return $tools;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function call(string $name, array $args): array
    {
        if (!in_array($name, self::NAMES, true)) {
            throw new \InvalidArgumentException("Unknown tool: {$name}");
        }
        if (!self::enabled()) {
            throw new \RuntimeException('Wiki gateway is not configured');
        }

        return match ($name) {
            self::SEARCH => $this->search(self::text($args, 'query'), self::limit($args)),
            self::GET => $this->page(self::text($args, 'title')),
            self::LIST => $this->list($args),
            self::EDIT => $this->edit($args),
        };
    }

    /** @return array<string, mixed> */
    private function search(string $query, int $limit): array
    {
        $body = $this->api('GET', ['action' => 'query', 'list' => 'search', 'srsearch' => $query,
            'srlimit' => $limit, 'srprop' => 'snippet|timestamp|size']);
        $pages = [];
        foreach ((array) ($body['query']['search'] ?? []) as $hit) {
            if (!is_array($hit)) {
                continue;
            }
            $pages[] = [
                'title' => (string) ($hit['title'] ?? ''),
                'snippet' => trim(html_entity_decode(strip_tags((string) ($hit['snippet'] ?? '')))),
                'updated_at' => $hit['timestamp'] ?? null,
                'size' => $hit['size'] ?? null,
            ];
        }

        return ['query' => $query, 'total' => (int) ($body['query']['searchinfo']['totalhits'] ?? count($pages)), 'pages' => $pages];
    }

    /** @return array<string, mixed> */
    private function page(string $title): array
    {
        $page = $this->currentPage($title, true);
        if ($page === null) {
            return ['title' => $title, 'exists' => false];
        }
        $revision = $page['revisions'][0];
        $text = (string) ($revision['slots']['main']['content'] ?? $revision['content'] ?? '');

        return [
            'title' => (string) $page['title'],
            'exists' => true,
            'url' => $page['fullurl'] ?? null,
            'revision_id' => (int) ($revision['revid'] ?? 0),
            'updated_at' => $revision['timestamp'] ?? null,
            'updated_by' => $revision['user'] ?? null,
            'categories' => array_values(array_map(
                static fn (array $c): string => preg_replace('/^[^:]+:/', '', (string) ($c['title'] ?? '')) ?? '',
                array_filter((array) ($page['categories'] ?? []), 'is_array'),
            )),
            'text' => mb_substr($text, 0, self::MAX_TEXT),
            'truncated' => mb_strlen($text) > self::MAX_TEXT,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function list(array $args): array
    {
        $prefix = trim((string) ($args['prefix'] ?? ''));
        $category = trim((string) preg_replace('/^(Category|Categoria):/i', '', trim((string) ($args['category'] ?? ''))));
        if (($prefix === '') === ($category === '')) {
            throw new \InvalidArgumentException('Give either prefix or category');
        }
        $limit = self::limit($args);
        $body = $category !== ''
            ? $this->api('GET', ['action' => 'query', 'list' => 'categorymembers',
                'cmtitle' => 'Category:' . $category, 'cmlimit' => $limit])
            : $this->api('GET', ['action' => 'query', 'list' => 'allpages', 'apprefix' => $prefix, 'aplimit' => $limit]);
        $items = (array) ($body['query'][$category !== '' ? 'categorymembers' : 'allpages'] ?? []);

        return ['titles' => array_values(array_map(static fn (array $p): string => (string) ($p['title'] ?? ''),
            array_filter($items, 'is_array')))];
    }

    /**
     * Strict conflict control: MediaWiki's baserevid alone lets the server auto-merge non-overlapping
     * changes, so the gateway also compares the base revision with the current one and refuses any
     * difference. An existing page is never overwritten without the revision the caller read.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function edit(array $args): array
    {
        $title = self::text($args, 'title');
        $text = self::text($args, 'text');
        $summary = self::text($args, 'summary');
        $base = $args['base_revision_id'] ?? null;
        if ($base !== null && (!is_int($base) || $base < 1)) {
            throw new \InvalidArgumentException('base_revision_id must be a positive integer');
        }

        $current = $this->currentPage($title, false);
        $currentRevision = $current !== null ? (int) ($current['revisions'][0]['revid'] ?? 0) : null;
        if ($current !== null && $base === null) {
            throw new \InvalidArgumentException('The page already exists; read it with wiki_get_page and pass its revision_id as base_revision_id');
        }
        if ($current === null && $base !== null) {
            throw new \InvalidArgumentException('The page no longer exists; read it again before editing');
        }
        if ($current !== null && $currentRevision !== $base) {
            throw new \InvalidArgumentException('The page changed since base_revision_id; read it again and redo the edit');
        }

        $params = [
            'action' => 'edit',
            'title' => $title,
            'text' => $text,
            'summary' => self::SUMMARY_PREFIX . $summary,
            'bot' => 1,
        ];
        // Same guards on the MediaWiki side, closing the window between the check above and the write.
        $params += $base !== null ? ['baserevid' => $base, 'nocreate' => 1] : ['createonly' => 1];
        $params['token'] = $this->csrfToken();
        $result = $this->api('POST', $params)['edit'] ?? [];
        if (($result['result'] ?? '') !== 'Success') {
            throw new \RuntimeException('Wiki edit was not saved');
        }

        return [
            'title' => (string) ($result['title'] ?? $title),
            'result' => 'Success',
            'created' => isset($result['new']),
            'unchanged' => isset($result['nochange']),
            'revision_id' => (int) ($result['newrevid'] ?? $result['oldrevid'] ?? $currentRevision ?? 0),
        ];
    }

    /** @return array<string, mixed>|null the page with its latest revision, or null when it does not exist */
    private function currentPage(string $title, bool $withContent): ?array
    {
        $params = ['action' => 'query', 'prop' => 'revisions|info', 'titles' => $title,
            'rvprop' => 'ids|timestamp|user' . ($withContent ? '|content' : ''), 'inprop' => 'url'];
        if ($withContent) {
            $params['prop'] .= '|categories';
            $params += ['rvslots' => 'main', 'cllimit' => 'max', 'redirects' => 1];
        }
        $body = $this->api('GET', $params);
        $page = array_values((array) ($body['query']['pages'] ?? []))[0] ?? [];
        if (!is_array($page) || isset($page['missing']) || isset($page['invalid']) || !isset($page['revisions'][0])) {
            return null;
        }

        return $page;
    }

    private function csrfToken(): string
    {
        $token = (string) ($this->api('GET', ['action' => 'query', 'meta' => 'tokens', 'type' => 'csrf'])['query']['tokens']['csrftoken'] ?? '');
        if ($token === '' || $token === '+\\') {
            throw new \RuntimeException('Wiki session has no edit permission');
        }

        return $token;
    }

    private function login(): void
    {
        $token = (string) ($this->send('GET', ['action' => 'query', 'meta' => 'tokens', 'type' => 'login'])['query']['tokens']['logintoken'] ?? '');
        $result = $this->send('POST', ['action' => 'login', 'lgname' => self::env('MEDIAWIKI_USER'),
            'lgpassword' => self::env('MEDIAWIKI_PASSWORD'), 'lgtoken' => $token])['login']['result'] ?? '';
        if ($result !== 'Success') {
            // The reason may echo the account name; keep it out of MCP responses.
            throw new \RuntimeException('Wiki login failed');
        }
        $this->loggedIn = true;
    }

    /**
     * Authenticated call. assert=user makes MediaWiki refuse the request instead of silently running it as an
     * anonymous visitor when the session expired; the gateway then logs in again once and retries.
     *
     * @param array<string, scalar> $params
     * @return array<string, mixed>
     */
    private function api(string $method, array $params): array
    {
        if (!$this->loggedIn) {
            $this->login();
        }
        $params['assert'] = 'user';
        try {
            return $this->send($method, $params);
        } catch (McpWikiSessionExpired) {
            $this->loggedIn = false;
            $this->login();
            if (isset($params['token'])) {
                // The CSRF token belongs to the expired session.
                $params['token'] = $this->csrfToken();
            }

            return $this->send($method, $params);
        }
    }

    /**
     * @param array<string, scalar> $params
     * @return array<string, mixed>
     */
    private function send(string $method, array $params): array
    {
        $response = ($this->http)($method, self::apiUrl(), $params + ['format' => 'json', 'formatversion' => 1]);
        $body = is_array($response['body'] ?? null) ? $response['body'] : [];
        if (($response['status'] ?? 0) !== 200) {
            throw new \RuntimeException('Wiki API unavailable (HTTP ' . (int) ($response['status'] ?? 0) . ')');
        }
        if (isset($body['error'])) {
            $code = (string) ($body['error']['code'] ?? 'error');
            throw match ($code) {
                'assertuserfailed', 'assertbotfailed' => new McpWikiSessionExpired('Wiki session expired'),
                'editconflict' => new \InvalidArgumentException('The page changed since base_revision_id; read it again and redo the edit'),
                'articleexists' => new \InvalidArgumentException('The page already exists; read it and pass base_revision_id'),
                'missingtitle' => new \InvalidArgumentException('The page no longer exists; read it again before editing'),
                'protectedpage', 'permissiondenied', 'cascadeprotected' => new \InvalidArgumentException('The wiki account may not edit this page'),
                default => new \RuntimeException('Wiki API error: ' . preg_replace('/[^a-z0-9_-]/i', '', $code)),
            };
        }

        return $body;
    }

    /**
     * Production transport. TLS is always verified (no opt-out): an expired certificate on the wiki makes the
     * gateway unavailable instead of sending the credential over an unverified channel.
     *
     * @param array<string, scalar> $params
     * @return array{status: int, body: mixed}
     */
    private function request(string $method, string $url, array $params): array
    {
        $this->cookies ??= new CookieJar();
        $this->client ??= new Client();
        $options = [
            'timeout' => 30,
            'connect_timeout' => 10,
            'http_errors' => false,
            'verify' => true,
            'allow_redirects' => false,
            'cookies' => $this->cookies,
            'headers' => ['Accept' => 'application/json', 'User-Agent' => 'ControleOnline-Mcp'],
        ];
        $options[$method === 'GET' ? 'query' : 'form_params'] = $params;
        try {
            $response = $this->client->request($method, $url, $options);
        } catch (GuzzleException) {
            return ['status' => 0, 'body' => null];
        }

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getBody(), true)];
    }

    private static function apiUrl(): string
    {
        $url = self::env('MEDIAWIKI_API_URL') ?: self::DEFAULT_API_URL;
        if (!str_starts_with(strtolower($url), 'https://')) {
            throw new \RuntimeException('Wiki gateway requires an https MEDIAWIKI_API_URL');
        }

        return $url;
    }

    /** @param array<string, mixed> $args */
    private static function text(array $args, string $key): string
    {
        $value = trim((string) ($args[$key] ?? ''));
        if ($value === '') {
            throw new \InvalidArgumentException("{$key} is required");
        }

        return $value;
    }

    /** @param array<string, mixed> $args */
    private static function limit(array $args): int
    {
        return max(1, min(self::MAX_LIMIT, (int) ($args['limit'] ?? 10)));
    }

    private static function env(string $key): string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return is_string($value) ? trim($value) : '';
    }
}
