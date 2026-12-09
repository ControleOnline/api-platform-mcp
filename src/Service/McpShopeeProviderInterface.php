<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * Shopee Open Platform tools (app-community#1208). Implemented by api-platform-integration;
 * every method must enforce company access and use only that company's shop connection.
 */
interface McpShopeeProviderInterface
{
    public function getStatus(int $companyId): array;
    public function listItems(int $companyId, int $offset = 0, int $pageSize = 50, array $statuses = []): array;
    public function getItem(int $companyId, int $itemId): array;
    public function listOrders(int $companyId, ?string $createdFrom = null, ?string $createdTo = null, ?string $cursor = null, int $pageSize = 50, ?string $status = null): array;
    public function getOrder(int $companyId, string $orderSn): array;
    public function getTrackingNumber(int $companyId, string $orderSn, ?string $packageNumber = null): array;
    public function importOrders(int $companyId, ?string $createdFrom = null, int $limit = 50): array;
    public function updateStock(int $companyId, int $itemId, int $modelId, int $stock): array;
    public function updatePrice(int $companyId, int $itemId, int $modelId, float $price): array;
    /** @param array{item_name?: string, item_sku?: string, description?: string} $fields */
    public function updateItem(int $companyId, int $itemId, array $fields): array;
    public function syncStock(int $companyId, array $skus = [], int $limit = 500): array;
}
