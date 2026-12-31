<?php

declare(strict_types=1);

namespace ControleOnline\Gateway;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * What the current user may do, as answered by the API (GET /api-catalog). Kept for a short time per token, never
 * across tokens; the API checks every call again, so a permission removed meanwhile only lingers in the list.
 */
final class CatalogReader
{
    /** Set on the MCP request when the API refuses its token, so the answer is a 401 and the client signs in again. */
    public const REJECTED_ATTRIBUTE = 'mcp_token_rejected';

    public function __construct(
        private readonly ApiClient $api,
        private readonly CacheItemPoolInterface $cache,
        private readonly RequestStack $requestStack,
        private readonly int $ttl = 60,
    ) {
    }

    /** @return array{areas: array<string, string>, operations: list<array<string, mixed>>} */
    public function catalog(bool $fresh = false): array
    {
        $request = $this->requestStack->getMainRequest();
        $token = (string) $request?->headers->get('Authorization');
        $item = $this->cache->getItem('mcp_catalog_' . hash('sha256', $token));
        if (!$fresh && $item->isHit()) {
            return $item->get();
        }

        $response = $this->api->request('GET', '/api-catalog');
        if ($response['status'] === 401) {
            $request?->attributes->set(self::REJECTED_ATTRIBUTE, true);
        }
        $body = $response['body'];
        if ($response['status'] !== 200 || !is_array($body) || !is_array($body['operations'] ?? null)) {
            throw new \RuntimeException("The API answered {$response['status']} to GET /api-catalog", $response['status']);
        }

        $catalog = ['areas' => (array) ($body['areas'] ?? []), 'operations' => $body['operations']];
        $this->cache->save($item->set($catalog)->expiresAfter($this->ttl));
        // Tokens change all the time and a file cache does not drop expired entries by itself.
        if ($this->cache instanceof PruneableInterface && random_int(1, 50) === 1) {
            $this->cache->prune();
        }

        return $catalog;
    }
}
