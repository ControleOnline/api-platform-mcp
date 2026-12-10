<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * Amazon SP-API tools (app-community#1209): schemas, argument validation and dispatch.
 * Writes are only listed when the server is not read-only and are blocked in the chat.
 */
trait McpAmazonTools
{
    /** Tools that change data on Amazon or create local orders. */
    public const AMAZON_WRITE_TOOLS = [
        'amazon_import_orders', 'amazon_update_listing_quantity', 'amazon_update_listing_price', 'amazon_sync_stock',
    ];

    public function canAmazon(): bool
    {
        return $this->amazonProvider !== null;
    }

    /** @return list<string> */
    public static function amazonToolNames(): array
    {
        return array_column(self::amazonDefinitions(true), 'name');
    }

    /** @return list<array<string, mixed>> */
    public static function amazonDefinitions(bool $includeWrite = true): array
    {
        $company = ['company_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Company id from list_my_companies.']];
        $sku = ['sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128]];
        $skus = ['skus' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 50]];
        $specs = [
            ['amazon_status', 'Amazon seller connection of the company (seller id, region, marketplaces, last sync). Never returns tokens.', $company, []],
            ['amazon_list_orders', 'Lists Amazon orders created after created_after (ISO-8601, default 7 days ago). Use next_token to paginate. Buyer PII is not returned.', $company + [
                'created_after' => ['type' => 'string'], 'next_token' => ['type' => 'string'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                'statuses' => ['type' => 'array', 'items' => ['type' => 'string']],
            ], []],
            ['amazon_get_order', 'Reads one Amazon order with its items (SKU, ASIN, quantities, prices).', $company + ['order_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]], ['order_id']],
            ['amazon_search_listings', 'Lists the seller listings (SKU, ASIN, status, quantity). Use page_token to paginate.', $company + [
                'page_token' => ['type' => 'string'], 'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
            ], []],
            ['amazon_get_listing', 'Reads one seller listing by SKU with offers, availability and issues.', $company + $sku, ['sku']],
            ['amazon_search_catalog', 'Searches the Amazon catalog by keywords (ASIN, title, brand).', $company + ['keywords' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 200]], ['keywords']],
            ['amazon_get_inventory', 'FBA inventory summaries (fulfillable and total quantity) of the seller, optionally by SKU.', $company + $skus + ['next_token' => ['type' => 'string']], []],
            ['amazon_get_feed', 'Status of an asynchronous feed (e.g. stock sync) and, when DONE, its processing summary and issues.', $company + ['feed_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]], ['feed_id']],
        ];
        if ($includeWrite) {
            $specs[] = ['amazon_import_orders', 'Imports recent Amazon orders as local sale orders (idempotent by Amazon order id; items linked by SKU).', $company + [
                'created_after' => ['type' => 'string'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
            ], []];
            $specs[] = ['amazon_update_listing_quantity', 'Sets the merchant-fulfilled stock of one SKU on Amazon.', $company + $sku + ['quantity' => ['type' => 'integer', 'minimum' => 0]], ['sku', 'quantity']];
            $specs[] = ['amazon_update_listing_price', 'Sets the offer price (with tax) of one SKU on Amazon.', $company + $sku + [
                'amount' => ['type' => 'number', 'exclusiveMinimum' => 0], 'currency' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 3],
            ], ['sku', 'amount']];
            $specs[] = ['amazon_sync_stock', 'Sends the local available stock of the company products (matched by SKU) to Amazon in one asynchronous feed. Track it with amazon_get_feed.', $company + $skus + [
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000],
            ], []];
        }

        return array_map(static fn (array $spec): array => ['name' => $spec[0], 'description' => $spec[1], 'inputSchema' => [
            'type' => 'object', 'properties' => $spec[2], 'required' => ['company_id', ...$spec[3]], 'additionalProperties' => false,
        ]], $specs);
    }

    public function callAmazon(string $name, array $arguments): array
    {
        $provider = $this->amazonProvider ?? throw new \RuntimeException('Amazon tools are not configured');
        $companyId = $arguments['company_id'] ?? null;
        if (!is_int($companyId) || $companyId < 1) {
            throw new \InvalidArgumentException('company_id is required');
        }

        return match ($name) {
            'amazon_status' => $provider->getStatus($companyId),
            'amazon_list_orders' => $provider->listOrders($companyId, $this->amazonString($arguments, 'created_after'), $this->amazonString($arguments, 'next_token'), $this->amazonInt($arguments, 'limit', 50, 1, 100), $this->amazonStrings($arguments, 'statuses')),
            'amazon_get_order' => $provider->getOrder($companyId, $this->amazonRequired($arguments, 'order_id')),
            'amazon_import_orders' => $provider->importOrders($companyId, $this->amazonString($arguments, 'created_after'), $this->amazonInt($arguments, 'limit', 20, 1, 50)),
            'amazon_search_listings' => $provider->searchListings($companyId, $this->amazonString($arguments, 'page_token'), $this->amazonInt($arguments, 'page_size', 20, 1, 20)),
            'amazon_get_listing' => $provider->getListing($companyId, $this->amazonRequired($arguments, 'sku')),
            'amazon_search_catalog' => $provider->searchCatalog($companyId, $this->amazonRequired($arguments, 'keywords')),
            'amazon_get_inventory' => $provider->getInventory($companyId, $this->amazonStrings($arguments, 'skus'), $this->amazonString($arguments, 'next_token')),
            'amazon_get_feed' => $provider->getFeed($companyId, $this->amazonRequired($arguments, 'feed_id')),
            'amazon_update_listing_quantity' => $provider->updateListingQuantity($companyId, $this->amazonRequired($arguments, 'sku'), $this->amazonInt($arguments, 'quantity', -1, 0, PHP_INT_MAX)),
            'amazon_update_listing_price' => $provider->updateListingPrice($companyId, $this->amazonRequired($arguments, 'sku'), $this->amazonAmount($arguments), strtoupper($this->amazonString($arguments, 'currency') ?? 'BRL')),
            'amazon_sync_stock' => $provider->syncStock($companyId, $this->amazonStrings($arguments, 'skus'), $this->amazonInt($arguments, 'limit', 500, 1, 10000)),
            default => throw new \InvalidArgumentException('Unknown Amazon tool'),
        };
    }

    private function amazonString(array $arguments, string $field): ?string
    {
        $value = $arguments[$field] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function amazonRequired(array $arguments, string $field): string
    {
        $value = $this->amazonString($arguments, $field);
        if ($value === null || strlen($value) > 200) {
            throw new \InvalidArgumentException($field . ' is required');
        }

        return $value;
    }

    private function amazonInt(array $arguments, string $field, int $default, int $min, int $max): int
    {
        $value = $arguments[$field] ?? $default;
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException($field . ' is invalid');
        }

        return $value;
    }

    private function amazonAmount(array $arguments): float
    {
        $amount = $arguments['amount'] ?? null;
        if ((!is_int($amount) && !is_float($amount)) || $amount <= 0) {
            throw new \InvalidArgumentException('amount is invalid');
        }

        return (float) $amount;
    }

    /** @return list<string> */
    private function amazonStrings(array $arguments, string $field): array
    {
        $values = $arguments[$field] ?? [];
        if (!is_array($values)) {
            throw new \InvalidArgumentException($field . ' must be a list');
        }

        return array_values(array_filter(array_map(static fn ($v): string => is_string($v) ? trim($v) : '', $values)));
    }
}
