<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * Amazon SP-API tools (app-community#1209). Implemented by api-platform-integration;
 * every method must enforce company access and use only that company's seller connection.
 */
interface McpAmazonProviderInterface
{
    public function getStatus(int $companyId): array;
    public function listOrders(int $companyId, ?string $createdAfter = null, ?string $nextToken = null, int $limit = 50, array $statuses = []): array;
    public function getOrder(int $companyId, string $orderId): array;
    public function importOrders(int $companyId, ?string $createdAfter = null, int $limit = 20): array;
    public function searchListings(int $companyId, ?string $pageToken = null, int $pageSize = 20): array;
    public function getListing(int $companyId, string $sku): array;
    public function searchCatalog(int $companyId, string $keywords): array;
    public function getInventory(int $companyId, array $skus = [], ?string $nextToken = null): array;
    public function updateListingQuantity(int $companyId, string $sku, int $quantity): array;
    public function updateListingPrice(int $companyId, string $sku, float $amount, string $currency = 'BRL'): array;
    public function syncStock(int $companyId, array $skus = [], int $limit = 500): array;
    public function getFeed(int $companyId, string $feedId): array;
}
