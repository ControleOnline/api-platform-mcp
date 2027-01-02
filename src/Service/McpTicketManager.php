<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Ticket manager where the AI opens tasks (ControleOnline/app-community#1819): GitHub, Jira, Trello or Notion.
 *
 * The company picks it in the config "ai-ticket-manager" and connects it on the integrations screen, which saves
 * the credentials as a private JSON config (TICKET_GITHUB, TICKET_JIRA, TICKET_TRELLO, TICKET_NOTION). Without a
 * choice, the platform GitHub (env GITHUB_ISSUES_TOKEN, ControleOnline organization) keeps being used.
 */
class McpTicketManager
{
    public const CONFIG_KEY = 'ai-ticket-manager';
    public const MANAGERS = ['github', 'jira', 'trello', 'notion'];
    public const BUNDLES = [
        'github' => 'TICKET_GITHUB',
        'jira' => 'TICKET_JIRA',
        'trello' => 'TICKET_TRELLO',
        'notion' => 'TICKET_NOTION',
    ];
    private const REQUIRED = [
        'github' => ['TOKEN', 'OWNER', 'REPO'],
        'jira' => ['BASE_URL', 'EMAIL', 'API_TOKEN', 'PROJECT_KEY'],
        'trello' => ['API_KEY', 'TOKEN', 'LIST_ID'],
        'notion' => ['TOKEN', 'DATABASE_ID'],
    ];
    private const NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/';

    /** @var callable(string, string, array<string, mixed>): array{status: int, body: mixed} */
    private $http;

    public function __construct(
        private readonly ConfigService $configs,
        ?callable $http = null,
    ) {
        $this->http = $http ?? self::request(...);
    }

    /**
     * Manager chosen and connected by the company, with its settings; null = platform GitHub (env).
     *
     * @return array{manager: string, settings: array<string, string>}|null
     */
    public function configured(?People $company): ?array
    {
        $manager = strtolower(trim((string) $this->configs->getConfig($company, self::CONFIG_KEY)));
        if (!in_array($manager, self::MANAGERS, true)) {
            return null;
        }
        $raw = $this->configs->getConfig($company, self::BUNDLES[$manager], true);
        $settings = [];
        foreach (is_array($raw) ? $raw : [] as $key => $value) {
            if (is_scalar($value)) {
                $settings[strtoupper((string) $key)] = trim((string) $value);
            }
        }
        foreach (self::REQUIRED[$manager] as $key) {
            if (($settings[$key] ?? '') === '') {
                return null;
            }
        }

        return ['manager' => $manager, 'settings' => $settings];
    }

    /** Human name of the manager, for the AI and the issue texts. */
    public static function label(string $manager): string
    {
        return ['github' => 'GitHub', 'jira' => 'Jira', 'trello' => 'Trello', 'notion' => 'Notion'][$manager] ?? $manager;
    }

    /**
     * Opens the task in the manager.
     *
     * @param array{manager: string, settings: array<string, string>} $target from configured()
     * @return array{id: string, url: string, issue?: array<string, mixed>} issue only for GitHub
     */
    public function create(array $target, string $title, string $body, ?string $repository = null): array
    {
        $title = mb_substr(trim($title), 0, 200);
        $s = $target['settings'];

        return match ($target['manager']) {
            'github' => $this->github($s, $title, $body, $repository),
            'jira' => $this->jira($s, $title, $body),
            'trello' => $this->trello($s, $title, $body),
            'notion' => $this->notion($s, $title, $body),
            default => throw new \InvalidArgumentException('Unknown ticket manager.'),
        };
    }

    /** @param array<string, string> $s */
    private function github(array $s, string $title, string $body, ?string $repository): array
    {
        $repo = trim((string) $repository) ?: $s['REPO'];
        if (preg_match(self::NAME, $s['OWNER']) !== 1 || preg_match(self::NAME, $repo) !== 1 || str_contains($repo . $s['OWNER'], '..')) {
            throw new \InvalidArgumentException('GitHub owner/repository invalid.');
        }
        $response = ($this->http)('POST', "https://api.github.com/repos/{$s['OWNER']}/{$repo}/issues", [
            'headers' => ['Authorization' => 'Bearer ' . $s['TOKEN'], 'Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'],
            'json' => ['title' => $title, 'body' => $body],
        ]);
        self::expect($response, 201, 'GitHub');
        $issue = is_array($response['body']) ? $response['body'] : [];

        // issue: the GitHub answer, so a ControleOnline issue can be assigned and put on the board (McpGithubIssuePublisher).
        return ['id' => '#' . ($issue['number'] ?? ''), 'url' => (string) ($issue['html_url'] ?? ''), 'issue' => $issue];
    }

    /** @param array<string, string> $s */
    private function jira(array $s, string $title, string $body): array
    {
        $base = rtrim($s['BASE_URL'], '/');
        $host = (string) parse_url($base, PHP_URL_HOST);
        // Only Jira Cloud: the URL comes from a config screen and must not point the server anywhere else.
        if (parse_url($base, PHP_URL_SCHEME) !== 'https' || preg_match('/^[a-z0-9-]+\.atlassian\.net$/i', $host) !== 1) {
            throw new \InvalidArgumentException('Jira URL must be https://<site>.atlassian.net.');
        }
        $paragraphs = [];
        foreach (preg_split('/\R/u', $body) ?: [] as $line) {
            if (trim($line) !== '') {
                $paragraphs[] = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $line]]];
            }
        }
        $response = ($this->http)('POST', "https://{$host}/rest/api/3/issue", [
            'auth' => [$s['EMAIL'], $s['API_TOKEN']],
            'headers' => ['Accept' => 'application/json'],
            'json' => ['fields' => [
                'project' => ['key' => $s['PROJECT_KEY']],
                'summary' => $title,
                'issuetype' => ['name' => ($s['ISSUE_TYPE'] ?? '') !== '' ? $s['ISSUE_TYPE'] : 'Task'],
                'description' => ['type' => 'doc', 'version' => 1, 'content' => $paragraphs],
            ]],
        ]);
        self::expect($response, 201, 'Jira');
        $key = (string) ($response['body']['key'] ?? '');

        return ['id' => $key, 'url' => "https://{$host}/browse/{$key}"];
    }

    /** @param array<string, string> $s */
    private function trello(array $s, string $title, string $body): array
    {
        $response = ($this->http)('POST', 'https://api.trello.com/1/cards', [
            'query' => ['key' => $s['API_KEY'], 'token' => $s['TOKEN']],
            'json' => ['idList' => $s['LIST_ID'], 'name' => $title, 'desc' => mb_substr($body, 0, 16000)],
        ]);
        self::expect($response, 200, 'Trello');

        return ['id' => (string) ($response['body']['idShort'] ?? $response['body']['id'] ?? ''), 'url' => (string) ($response['body']['shortUrl'] ?? $response['body']['url'] ?? '')];
    }

    /** @param array<string, string> $s */
    private function notion(array $s, string $title, string $body): array
    {
        $children = [];
        foreach (preg_split('/\R/u', $body) ?: [] as $line) {
            if (trim($line) !== '' && count($children) < 100) {
                $children[] = ['object' => 'block', 'type' => 'paragraph', 'paragraph' => [
                    'rich_text' => [['type' => 'text', 'text' => ['content' => mb_substr($line, 0, 2000)]]],
                ]];
            }
        }
        $titleProperty = ($s['TITLE_PROPERTY'] ?? '') !== '' ? $s['TITLE_PROPERTY'] : 'Name';
        $response = ($this->http)('POST', 'https://api.notion.com/v1/pages', [
            'headers' => ['Authorization' => 'Bearer ' . $s['TOKEN'], 'Notion-Version' => '2022-06-28'],
            'json' => [
                'parent' => ['database_id' => $s['DATABASE_ID']],
                'properties' => [$titleProperty => ['title' => [['text' => ['content' => $title]]]]],
                'children' => $children,
            ],
        ]);
        self::expect($response, 200, 'Notion');

        return ['id' => (string) ($response['body']['id'] ?? ''), 'url' => (string) ($response['body']['url'] ?? '')];
    }

    /** @param array{status: int, body: mixed} $response */
    private static function expect(array $response, int $status, string $service): void
    {
        if ($response['status'] !== $status) {
            throw new \RuntimeException("{$service} did not create the task (HTTP {$response['status']}).");
        }
    }

    /**
     * @param array<string, mixed> $options Guzzle options
     * @return array{status: int, body: mixed}
     */
    public static function request(string $method, string $url, array $options): array
    {
        $options += ['timeout' => 20, 'http_errors' => false];
        $options['headers'] = ($options['headers'] ?? []) + ['User-Agent' => 'ControleOnline-Api'];
        try {
            $response = (new Client())->request($method, $url, $options);
        } catch (GuzzleException $e) {
            return ['status' => 0, 'body' => ['message' => $e->getMessage()]];
        }

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getBody(), true)];
    }
}
