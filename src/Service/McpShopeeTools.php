<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * Shopee Open Platform tools (app-community#1208): schemas, argument validation and dispatch.
 * Writes are only listed when the server is not read-only and are blocked in the chat.
 */
trait McpShopeeTools
{
    /** Tools that change data on Shopee or create local orders. */
    public const SHOPEE_WRITE_TOOLS = [
        'shopee_import_orders', 'shopee_update_stock', 'shopee_update_price', 'shopee_update_item', 'shopee_sync_stock',
    ];
    private const SHOPEE_ITEM_STATUSES = ['NORMAL', 'UNLIST', 'BANNED', 'REVIEWING', 'SELLER_DELETE', 'SHOPEE_DELETE'];
    private const SHOPEE_ORDER_STATUSES = [
        'UNPAID', 'READY_TO_SHIP', 'PROCESSED', 'SHIPPED', 'COMPLETED', 'IN_CANCEL', 'CANCELLED', 'INVOICE_PENDING',
        'TO_CONFIRM_RECEIVE', 'TO_RETURN', 'RETRY_SHIP',
    ];

    public function canShopee(): bool
    {
        return $this->shopeeProvider !== null;
    }

    /** @return list<string> */
    public static function shopeeToolNames(): array
    {
        return array_column(self::shopeeDefinitions(true), 'name');
    }

    /** @return list<array<string, mixed>> */
    public static function shopeeDefinitions(bool $includeWrite = true): array
    {
        $company = ['company_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Company id from list_my_companies.']];
        $item = ['item_id' => ['type' => 'integer', 'minimum' => 1]];
        $model = ['model_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Variation id; 0 (default) for items without variations.']];
        $orderSn = ['order_sn' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]];
        $specs = [
            ['shopee_status', 'Shopee shop connection of the company (shop id, last sync, last error). Never returns tokens.', $company, []],
            ['shopee_list_items', 'Lists the shop products with SKU, price and available stock. Use next_offset to paginate.', $company + [
                'offset' => ['type' => 'integer', 'minimum' => 0],
                'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                'statuses' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::SHOPEE_ITEM_STATUSES], 'maxItems' => 6],
            ], []],
            ['shopee_get_item', 'Reads one Shopee product with its variations (model id, SKU, price, stock).', $company + $item, ['item_id']],
            ['shopee_list_orders', 'Lists Shopee orders created between created_from and created_to (ISO-8601; default last 7 days, max 15-day window). Use next_cursor to paginate. Buyer PII is not returned.', $company + [
                'created_from' => ['type' => 'string'], 'created_to' => ['type' => 'string'], 'cursor' => ['type' => 'string'],
                'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                'status' => ['type' => 'string', 'enum' => self::SHOPEE_ORDER_STATUSES],
            ], []],
            ['shopee_get_order', 'Reads one Shopee order with items (SKU, quantity, unit price), packages and carrier.', $company + $orderSn, ['order_sn']],
            ['shopee_get_tracking_number', 'Tracking number of a shipped Shopee order (optionally of one package).', $company + $orderSn + [
                'package_number' => ['type' => 'string', 'maxLength' => 64],
            ], ['order_sn']],
        ];
        if ($includeWrite) {
            $specs[] = ['shopee_import_orders', 'Imports recent Shopee orders as local sale orders (idempotent by order_sn; items linked by SKU).', $company + [
                'created_from' => ['type' => 'string'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ], []];
            $specs[] = ['shopee_update_stock', 'Sets the seller stock of one Shopee product or variation.', $company + $item + $model + [
                'stock' => ['type' => 'integer', 'minimum' => 0],
            ], ['item_id', 'stock']];
            $specs[] = ['shopee_update_price', 'Sets the original price of one Shopee product or variation.', $company + $item + $model + [
                'price' => ['type' => 'number', 'exclusiveMinimum' => 0],
            ], ['item_id', 'price']];
            $specs[] = ['shopee_update_item', 'Updates name, SKU and/or description of an existing Shopee product (creating listings is not supported).', $company + $item + [
                'item_name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'item_sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                'description' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 5000],
            ], ['item_id']];
            $specs[] = ['shopee_sync_stock', 'Sends the local available stock of the company products (matched by SKU to item or variation SKU) to Shopee; unchanged quantities are skipped.', $company + [
                'skus' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 500],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 2000],
            ], []];
        }

        return array_map(static fn (array $spec): array => ['name' => $spec[0], 'description' => $spec[1], 'inputSchema' => [
            'type' => 'object', 'properties' => $spec[2], 'required' => ['company_id', ...$spec[3]], 'additionalProperties' => false,
        ]], $specs);
    }

    public function callShopee(string $name, array $arguments): array
    {
        $provider = $this->shopeeProvider ?? throw new \RuntimeException('Shopee tools are not configured');
        $companyId = $arguments['company_id'] ?? null;
        if (!is_int($companyId) || $companyId < 1) {
            throw new \InvalidArgumentException('company_id is required');
        }

        return match ($name) {
            'shopee_status' => $provider->getStatus($companyId),
            'shopee_list_items' => $provider->listItems($companyId, $this->shopeeInt($arguments, 'offset', 0, 0, PHP_INT_MAX), $this->shopeeInt($arguments, 'page_size', 50, 1, 100), $this->shopeeEnumList($arguments, 'statuses', self::SHOPEE_ITEM_STATUSES)),
            'shopee_get_item' => $provider->getItem($companyId, $this->shopeeInt($arguments, 'item_id', 0, 1, PHP_INT_MAX)),
            'shopee_list_orders' => $provider->listOrders($companyId, $this->shopeeString($arguments, 'created_from'), $this->shopeeString($arguments, 'created_to'), $this->shopeeString($arguments, 'cursor'), $this->shopeeInt($arguments, 'page_size', 50, 1, 100), $this->shopeeEnum($arguments, 'status', self::SHOPEE_ORDER_STATUSES)),
            'shopee_get_order' => $provider->getOrder($companyId, $this->shopeeRequired($arguments, 'order_sn', 64)),
            'shopee_get_tracking_number' => $provider->getTrackingNumber($companyId, $this->shopeeRequired($arguments, 'order_sn', 64), $this->shopeeString($arguments, 'package_number')),
            'shopee_import_orders' => $provider->importOrders($companyId, $this->shopeeString($arguments, 'created_from'), $this->shopeeInt($arguments, 'limit', 50, 1, 100)),
            'shopee_update_stock' => $provider->updateStock($companyId, $this->shopeeInt($arguments, 'item_id', 0, 1, PHP_INT_MAX), $this->shopeeInt($arguments, 'model_id', 0, 0, PHP_INT_MAX), $this->shopeeInt($arguments, 'stock', -1, 0, PHP_INT_MAX)),
            'shopee_update_price' => $provider->updatePrice($companyId, $this->shopeeInt($arguments, 'item_id', 0, 1, PHP_INT_MAX), $this->shopeeInt($arguments, 'model_id', 0, 0, PHP_INT_MAX), $this->shopeePrice($arguments)),
            'shopee_update_item' => $provider->updateItem($companyId, $this->shopeeInt($arguments, 'item_id', 0, 1, PHP_INT_MAX), $this->shopeeItemFields($arguments)),
            'shopee_sync_stock' => $provider->syncStock($companyId, $this->shopeeStrings($arguments, 'skus', 500), $this->shopeeInt($arguments, 'limit', 500, 1, 2000)),
            default => throw new \InvalidArgumentException('Unknown Shopee tool'),
        };
    }

    private function shopeeString(array $arguments, string $field): ?string
    {
        $value = $arguments[$field] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new \InvalidArgumentException($field . ' must be a string');
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function shopeeRequired(array $arguments, string $field, int $maxLength): string
    {
        $value = $this->shopeeString($arguments, $field);
        if ($value === null || strlen($value) > $maxLength) {
            throw new \InvalidArgumentException($field . ' is required');
        }

        return $value;
    }

    private function shopeeInt(array $arguments, string $field, int $default, int $min, int $max): int
    {
        $value = $arguments[$field] ?? $default;
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException($field . ' is invalid');
        }

        return $value;
    }

    private function shopeePrice(array $arguments): float
    {
        $price = $arguments['price'] ?? null;
        if ((!is_int($price) && !is_float($price)) || $price <= 0) {
            throw new \InvalidArgumentException('price is invalid');
        }

        return (float) $price;
    }

    private function shopeeEnum(array $arguments, string $field, array $allowed): ?string
    {
        $value = $this->shopeeString($arguments, $field);
        if ($value !== null && !in_array(strtoupper($value), $allowed, true)) {
            throw new \InvalidArgumentException($field . ' is invalid');
        }

        return $value !== null ? strtoupper($value) : null;
    }

    /** @return list<string> */
    private function shopeeEnumList(array $arguments, string $field, array $allowed): array
    {
        $values = array_map('strtoupper', $this->shopeeStrings($arguments, $field, count($allowed)));
        if (array_diff($values, $allowed) !== []) {
            throw new \InvalidArgumentException($field . ' is invalid');
        }

        return $values;
    }

    /** @return list<string> */
    private function shopeeStrings(array $arguments, string $field, int $maxItems): array
    {
        $values = $arguments[$field] ?? [];
        if (!is_array($values) || count($values) > $maxItems) {
            throw new \InvalidArgumentException($field . ' must be a list of at most ' . $maxItems . ' items');
        }

        return array_values(array_filter(array_map(static fn ($v): string => is_string($v) ? trim($v) : '', $values)));
    }

    /** @return array{item_name?: string, item_sku?: string, description?: string} */
    private function shopeeItemFields(array $arguments): array
    {
        $fields = [];
        foreach (['item_name' => 255, 'item_sku' => 100, 'description' => 5000] as $field => $maxLength) {
            $value = $this->shopeeString($arguments, $field);
            if ($value === null) {
                continue;
            }
            if (mb_strlen($value) > $maxLength) {
                throw new \InvalidArgumentException($field . ' is too long');
            }
            $fields[$field] = $value;
        }
        if ($fields === []) {
            throw new \InvalidArgumentException('item_name, item_sku or description is required');
        }

        return $fields;
    }
}
