<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/** One source of a company's knowledge base (MediaWiki, WordPress...). */
interface McpKnowledgeSourceClient
{
    /** @return list<array{id: string, title: string, url: string, snippet: string}> */
    public function search(string $query, int $limit): array;

    /** @return array{id: string, title: string, url: string, text: string}|null */
    public function get(string $id): ?array;

    /**
     * What the source can be filtered by (WordPress post types, MediaWiki categories), for the settings screen.
     *
     * @return list<array{value: string, label: string}>
     */
    public function options(): array;
}
