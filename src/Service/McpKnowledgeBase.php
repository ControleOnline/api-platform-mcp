<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\Module;
use ControleOnline\Entity\People;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Knowledge base of a company (app-community#1805): the documentation sources it configured in the AI settings
 * (configs.config_key = ai-knowledge-sources), each a MediaWiki or a WordPress site. The AI searches them with
 * knowledge_search / knowledge_get and answers with the article and its link. Passwords and API keys stay on
 * the server; the UI receives them masked.
 */
class McpKnowledgeBase
{
    public const CONFIG_KEY = 'ai-knowledge-sources';
    public const TYPES = ['mediawiki' => 'MediaWiki', 'wordpress' => 'WordPress'];
    public const SEARCH = 'knowledge_search';
    public const GET = 'knowledge_get';
    public const NAMES = [self::SEARCH, self::GET];
    private const MAX_SOURCES = 10;

    /** @var callable(string, string, array<string, mixed>): array{status: int, body: mixed} */
    private $http;

    /** @var list<string> links of the articles read in the current answer (knowledge_get) */
    protected array $readLinks = [];
    /** @var list<string> links found by the last knowledge_search of the current answer */
    protected array $searchLinks = [];

    /** @param (callable(string, string, array<string, mixed>): array{status: int, body: mixed})|null $http */
    public function __construct(private readonly ?EntityManagerInterface $em = null, ?callable $http = null)
    {
        $jar = $http === null ? new CookieJar() : null;
        $this->http = $http ?? static function (string $method, string $url, array $options) use ($jar): array {
            try {
                $response = (new Client())->request($method, $url, $options + ['timeout' => 20, 'http_errors' => false,
                    'cookies' => $jar, 'headers' => ['Accept' => 'application/json', 'User-Agent' => 'ControleOnline-Mcp']]);
            } catch (GuzzleException) {
                return ['status' => 0, 'body' => null];
            }

            return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getBody(), true)];
        };
    }

    /** @return list<array{name: string, description: string, schema: array<string, mixed>}> */
    public static function definitions(): array
    {
        return [
            [
                'name' => self::SEARCH,
                'description' => 'Searches the company documentation (its knowledge base: wiki, site) and returns matching '
                    . 'articles with a snippet and the public link (url). Use short keywords in the language of the articles.',
                'schema' => ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string', 'minLength' => 1],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                ], 'required' => ['query'], 'additionalProperties' => false],
            ],
            [
                'name' => self::GET,
                'description' => 'Reads one article found by knowledge_search (give its source and id) and returns its text and link.',
                'schema' => ['type' => 'object', 'properties' => [
                    'source' => ['type' => 'string', 'minLength' => 1],
                    'id' => ['type' => 'string', 'minLength' => 1],
                ], 'required' => ['source', 'id'], 'additionalProperties' => false],
            ],
        ];
    }

    public function hasSources(?People $company): bool
    {
        return $company !== null && $this->enabledSources($company) !== [];
    }

    /** @param array<string, mixed> $args */
    public function execute(People $company, string $name, array $args): string
    {
        $result = match ($name) {
            self::SEARCH => $this->search($company, self::text($args, 'query'), max(1, min(10, (int) ($args['limit'] ?? 5)))),
            self::GET => $this->get($company, self::text($args, 'source'), self::text($args, 'id')),
            default => throw new \InvalidArgumentException("Unknown tool: {$name}"),
        };

        return mb_substr((string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 20000);
    }

    /** @return array<string, mixed> */
    public function search(People $company, string $query, int $limit = 5): array
    {
        $results = [];
        $errors = [];
        foreach ($this->enabledSources($company) as $source) {
            try {
                foreach ($this->client($source)->search($query, $limit) as $hit) {
                    $results[] = ['source' => $source['id'], 'source_label' => $source['label']] + $hit;
                }
            } catch (\Throwable) {
                $errors[] = $source['label'] . ' indisponível';
            }
        }

        $this->searchLinks = array_values(array_filter(array_map(static fn (array $r): string => (string) ($r['url'] ?? ''), $results)));

        return ['query' => $query, 'results' => $results] + ($errors !== [] ? ['errors' => $errors] : []);
    }

    /** @return array<string, mixed> */
    public function get(People $company, string $sourceId, string $id): array
    {
        foreach ($this->enabledSources($company) as $source) {
            if ($source['id'] === $sourceId) {
                $article = $this->client($source)->get($id);

                if ($article === null) {
                    return ['found' => false];
                }
                if (($article['url'] ?? '') !== '') {
                    $this->readLinks[] = (string) $article['url'];
                }
                // Models tend to drop the link when they paraphrase the article; the result itself asks for it.
                $link = ($article['url'] ?? '') !== ''
                    ? ['answer_rule' => 'Se usar este artigo na resposta, termine a mensagem com o link: ' . $article['url']] : [];

                return ['found' => true, 'source' => $source['id'], 'source_label' => $source['label']] + $link + $article;
            }
        }
        throw new \InvalidArgumentException("Unknown knowledge source: {$sourceId}");
    }

    /** Forgets the links of the previous answer; call before each AI run. */
    public function resetLinks(): void
    {
        $this->readLinks = [];
        $this->searchLinks = [];
    }

    /**
     * Every answer built on the knowledge base carries the article link (Luiz, 04/12/2026): when the model left it
     * out, the articles it read are appended (or, if it only searched, the best search hit).
     */
    public function withLinks(string $answer): string
    {
        $links = array_values(array_unique($this->readLinks !== [] ? $this->readLinks : array_slice($this->searchLinks, 0, 1)));
        $this->resetLinks();
        if ($links === []) {
            return $answer;
        }
        foreach ($links as $link) {
            if (str_contains($answer, $link)) {
                return $answer;
            }
        }
        $links = array_slice($links, 0, 2);

        return rtrim($answer) . "

" . (count($links) === 1 ? 'Artigo: ' . $links[0] : "Artigos:
" . implode("
", $links));
    }

    /** @return array{types: array<string, string>, sources: list<array<string, mixed>>} */
    public function forUi(People $company): array
    {
        return ['types' => self::TYPES, 'sources' => array_map(static fn (array $s): array => [
            'id' => $s['id'], 'type' => $s['type'], 'label' => $s['label'], 'url' => $s['url'], 'user' => $s['user'],
            'enabled' => $s['enabled'], 'filters' => $s['filters'], 'has_secret' => $s['secret'] !== '',
            'secret_masked' => $s['secret'] !== '' ? self::mask($s['secret']) : null,
        ], $this->load($company))];
    }

    /**
     * Replaces the company's sources. A secret left empty or still masked keeps the saved one of the same id.
     *
     * @param list<array<string, mixed>> $sources
     * @return list<array<string, mixed>>
     */
    public function save(People $company, array $sources): array
    {
        $previous = [];
        foreach ($this->load($company) as $source) {
            $previous[$source['id']] = $source;
        }
        $saved = [];
        foreach (array_slice(array_values(array_filter($sources, 'is_array')), 0, self::MAX_SOURCES) as $incoming) {
            $type = strtolower(trim((string) ($incoming['type'] ?? '')));
            $url = trim((string) ($incoming['url'] ?? ''));
            if (!isset(self::TYPES[$type])) {
                throw new \InvalidArgumentException('Knowledge source type must be one of: ' . implode(', ', array_keys(self::TYPES)));
            }
            if (!preg_match('#^https://[^\s/]+#i', $url)) {
                throw new \InvalidArgumentException('Knowledge source URL must start with https://');
            }
            $id = preg_replace('/[^a-z0-9-]/', '', strtolower((string) ($incoming['id'] ?? ''))) ?: substr(bin2hex(random_bytes(4)), 0, 8);
            $secret = trim((string) ($incoming['secret'] ?? ''));
            if ($secret === '' || str_contains($secret, '*')) {
                $secret = (string) ($previous[$id]['secret'] ?? '');
            }
            $saved[] = [
                'id' => $id,
                'type' => $type,
                'label' => trim((string) ($incoming['label'] ?? '')) ?: self::TYPES[$type],
                'url' => rtrim($url, '/'),
                'user' => trim((string) ($incoming['user'] ?? '')),
                'secret' => $secret,
                'enabled' => (bool) ($incoming['enabled'] ?? true),
                'filters' => self::filters($incoming['filters'] ?? []),
            ];
        }
        $this->store($company, $saved);

        return $this->forUi($company)['sources'];
    }

    /**
     * Post types (WordPress) or categories (MediaWiki) of a source being configured, for the settings screen.
     * A source already saved (same id) reuses its stored secret when none is typed.
     *
     * @param array<string, mixed> $input type, url, user, secret, id
     * @return list<array{value: string, label: string}>
     */
    public function options(People $company, array $input): array
    {
        $type = strtolower(trim((string) ($input['type'] ?? '')));
        $url = rtrim(trim((string) ($input['url'] ?? '')), '/');
        if (!isset(self::TYPES[$type]) || !preg_match('#^https://[^\s/]+#i', $url)) {
            throw new \InvalidArgumentException('Give the type and an https:// address of the source');
        }
        $secret = trim((string) ($input['secret'] ?? ''));
        if ($secret === '' || str_contains($secret, '*')) {
            foreach ($this->load($company) as $saved) {
                if ($saved['id'] === (string) ($input['id'] ?? '')) {
                    $secret = $saved['secret'];
                }
            }
        }

        return $this->client(['type' => $type, 'url' => $url, 'user' => trim((string) ($input['user'] ?? '')),
            'secret' => $secret, 'filters' => []])->options();
    }

    /** Text of HTML or a search snippet, for the model. */
    public static function plain(string $html, int $max): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['<br', '</p>', '</li>', '</h'], ["\n<br", "</p>\n", "</li>\n", "\n</h"], $html)),
            ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace("/[ \t]+/", ' ', preg_replace("/\n{3,}/", "\n\n", $text) ?? $text) ?? $text);

        return mb_substr($text, 0, $max);
    }

    private function client(array $source): McpKnowledgeSourceClient
    {
        return $source['type'] === 'wordpress'
            ? new McpKnowledgeWordPress($this->http, $source['url'], $source['user'], $source['secret'], $source['filters'])
            : new McpKnowledgeMediaWiki($this->http, $source['url'], $source['user'], $source['secret'], $source['filters']);
    }

    /** @return list<array{id: string, type: string, label: string, url: string, user: string, secret: string, enabled: bool, filters: list<string>}> */
    private function enabledSources(People $company): array
    {
        return array_values(array_filter($this->load($company), static fn (array $s): bool => $s['enabled']));
    }

    /** @return list<array{id: string, type: string, label: string, url: string, user: string, secret: string, enabled: bool, filters: list<string>}> */
    private function load(People $company): array
    {
        $decoded = json_decode((string) $this->row($company)?->getConfigValue(), true);
        $out = [];
        foreach (is_array($decoded) ? $decoded : [] as $s) {
            if (is_array($s) && isset(self::TYPES[$s['type'] ?? '']) && ($s['url'] ?? '') !== '' && ($s['id'] ?? '') !== '') {
                $out[] = ['id' => (string) $s['id'], 'type' => (string) $s['type'], 'label' => (string) ($s['label'] ?? $s['type']),
                    'url' => (string) $s['url'], 'user' => (string) ($s['user'] ?? ''), 'secret' => (string) ($s['secret'] ?? ''),
                    'enabled' => (bool) ($s['enabled'] ?? true), 'filters' => self::filters($s['filters'] ?? [])];
            }
        }

        return $out;
    }

    private function row(People $company): ?Config
    {
        $row = $this->em?->getRepository(Config::class)->findOneBy(['people' => $company, 'configKey' => self::CONFIG_KEY]);

        return $row instanceof Config ? $row : null;
    }

    /** @param list<array<string, mixed>> $sources */
    private function store(People $company, array $sources): void
    {
        $em = $this->em ?? throw new \RuntimeException('Knowledge base storage is not configured');
        $row = $this->row($company);
        if ($row === null) {
            $row = new Config();
            $row->setPeople($company);
            $row->setConfigKey(self::CONFIG_KEY);
            $row->setVisibility('private');
            $em->persist($row);
        }
        if ($row->getModule() === null) {
            $module = null;
            foreach (['mcp', 'config', 'common'] as $name) {
                $module ??= $em->getRepository(Module::class)->findOneBy(['name' => $name]);
            }
            $module ??= $em->getRepository(Module::class)->findOneBy([], ['id' => 'ASC']);
            if ($module instanceof Module) {
                $row->setModule($module);
            }
        }
        $row->setConfigValue((string) json_encode($sources, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $em->flush();
    }

    /** @return list<string> */
    private static function filters(mixed $values): array
    {
        $out = [];
        foreach (is_array($values) ? $values : [] as $value) {
            $value = trim((string) $value);
            if ($value !== '' && mb_strlen($value) <= 200 && !in_array($value, $out, true)) {
                $out[] = $value;
            }
        }

        return array_slice($out, 0, 100);
    }

    /** @param array<string, mixed> $args */
    private static function text(array $args, string $key): string
    {
        $value = trim((string) ($args[$key] ?? ''));

        return $value !== '' ? $value : throw new \InvalidArgumentException("{$key} is required");
    }

    private static function mask(string $secret): string
    {
        $len = strlen($secret);

        return $len <= 8 ? str_repeat('*', $len) : substr($secret, 0, 2) . str_repeat('*', $len - 4) . substr($secret, -2);
    }
}
