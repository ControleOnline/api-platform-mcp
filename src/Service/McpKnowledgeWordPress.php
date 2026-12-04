<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * WordPress source of a company's knowledge base, through the REST API (/wp-json/wp/v2). Public posts and pages
 * need no account; with a user and an application password (Users > Profile > Application Passwords) the
 * requests are authenticated. The password never leaves the server.
 */
class McpKnowledgeWordPress implements McpKnowledgeSourceClient
{
    private const TYPES = ['pages', 'posts'];
    private const MAX_TEXT = 60000;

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
        $out = [];
        foreach (self::TYPES as $type) {
            $items = $this->call($type, ['search' => $query, 'per_page' => $limit, '_fields' => 'id,title,link,excerpt']);
            foreach (array_filter(is_array($items) ? $items : [], 'is_array') as $item) {
                $out[] = [
                    'id' => $type . ':' . (int) ($item['id'] ?? 0),
                    'title' => McpKnowledgeBase::plain((string) ($item['title']['rendered'] ?? ''), 200),
                    'url' => (string) ($item['link'] ?? ''),
                    'snippet' => McpKnowledgeBase::plain((string) ($item['excerpt']['rendered'] ?? ''), 300),
                ];
            }
        }

        return array_slice($out, 0, $limit);
    }

    public function get(string $id): ?array
    {
        [$type, $number] = array_pad(explode(':', $id, 2), 2, '');
        if (!in_array($type, self::TYPES, true) || !ctype_digit($number)) {
            throw new \InvalidArgumentException('WordPress id must look like pages:12 or posts:34 (from knowledge_search)');
        }
        $item = $this->call($type . '/' . $number, ['_fields' => 'id,title,link,content,modified']);
        if (!is_array($item) || !isset($item['id'])) {
            return null;
        }

        return [
            'id' => $id,
            'title' => McpKnowledgeBase::plain((string) ($item['title']['rendered'] ?? ''), 200),
            'url' => (string) ($item['link'] ?? ''),
            'updated_at' => $item['modified'] ?? null,
            'text' => McpKnowledgeBase::plain((string) ($item['content']['rendered'] ?? ''), self::MAX_TEXT),
        ];
    }

    /** @param array<string, scalar> $query */
    private function call(string $path, array $query): mixed
    {
        $options = ['query' => $query];
        if ($this->user !== '' && $this->password !== '') {
            $options['auth'] = [$this->user, $this->password];
        }
        $response = ($this->http)('GET', rtrim(trim($this->url), '/') . '/wp-json/wp/v2/' . $path, $options);
        $status = (int) ($response['status'] ?? 0);
        if ($status === 404) {
            return null;
        }
        if ($status !== 200) {
            throw new \RuntimeException('WordPress unavailable (HTTP ' . $status . ')');
        }

        return $response['body'] ?? null;
    }
}
