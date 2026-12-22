<?php

declare(strict_types=1);

namespace ControleOnline\Service;

interface McpMercadoLivreProviderInterface
{
    public function getStatus(int $companyId): array;
    public function getCurrentUser(int $companyId): array;
    public function searchItems(int $companyId, int $offset = 0, int $limit = 50): array;
    public function getItem(int $companyId, string $itemId): array;
    public function getItemDescription(int $companyId, string $itemId): array;
    public function getCategory(int $companyId, string $categoryId): array;
    public function getOrder(int $companyId, string $orderId): array;
    /** Financial result of an order: linked invoices, cost per product and profit (api-platform-integration#407). */
    public function getOrderFinance(int $companyId, string $orderId): array;
    public function searchOrders(int $companyId, int $offset = 0, int $limit = 50, ?string $status = null): array;
    public function importOrders(int $companyId, int $limit = 20, ?string $status = null): array;
    public function importProducts(int $companyId, int $showcaseId, int $limit = 50): array;

    /** GET /categories/{id}/attributes */
    public function getCategoryAttributes(int $companyId, string $categoryId): array;

    /**
     * POST /items (or POST /items/validate when $validateOnly). With
     * $pauseAfterCreate the new listing is paused right away and the final
     * status is reported. Must refuse duplicates by seller_custom_field (SKU).
     *
     * @param array<string, mixed> $item
     */
    public function createItem(int $companyId, array $item, bool $validateOnly = false, bool $pauseAfterCreate = true): array;

    /**
     * PUT /items/{id} with only the given fields.
     *
     * @param array<string, mixed> $fields
     */
    public function updateItem(int $companyId, string $itemId, array $fields): array;

    /** PUT /items/{id}/description */
    public function updateItemDescription(int $companyId, string $itemId, string $plainText): array;

    /** active | paused | closed */
    public function updateItemStatus(int $companyId, string $itemId, string $status): array;

    /** Pushes stock/price of the linked local product to the listing (existing integration sync). */
    public function syncItem(int $companyId, string $itemId): array;

    /** Clips of a listing with moderation status per site (GET /marketplace/items/{id}/clips). */
    public function getItemClips(int $companyId, string $itemId): array;

    /**
     * Uploads a clip (short vertical video, MP4/MOV/MPEG/AVI) to an active
     * listing (POST /marketplace/items/{id}/clips/upload). $content is the
     * raw file bytes; the clip enters Mercado Livre moderation (24-48h).
     */
    public function uploadItemClip(int $companyId, string $itemId, string $filename, string $content, ?string $siteId = null): array;
}
