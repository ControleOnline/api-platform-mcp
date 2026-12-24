<?php

declare(strict_types=1);

namespace ControleOnline\Service;

final class McpBusinessTools
{
    use McpLinkedInTools;
    use McpAmazonTools;
    use McpMarketingTools;
    use McpShopeeTools;
    use McpMercadoLivreWriteTools;
    /**
     * Mercado Livre tools that change data (remote listings or local records).
     * Over OAuth they require the mcp:write scope (McpServerService).
     */
    public const MERCADOLIVRE_WRITE_TOOLS = [
        'mercadolivre_import_orders', 'mercadolivre_import_products',
        'mercadolivre_create_item', 'mercadolivre_update_item', 'mercadolivre_update_item_description',
        'mercadolivre_update_item_status', 'mercadolivre_sync_item', 'mercadolivre_upload_item_clip',
    ];
    private const MERCADOLIVRE_ID_PATTERN = '/^[A-Z]{3}[0-9]{1,20}$/';
    private const DATASETS = [
        'sales', 'orders', 'invoices', 'products', 'inventory', 'wallets',
        'employees', 'clients', 'suppliers', 'salespeople', 'commissions',
        'configs', 'devices', 'displays', 'production_queue',
    ];

    public function __construct(
        private readonly ?McpReadQueryProviderInterface $provider = null,
        private readonly ?McpWriteOperationProviderInterface $writeProvider = null,
        private readonly ?McpLinkedInProviderInterface $linkedInProvider = null,
        private readonly ?McpMercadoLivreProviderInterface $mercadoLivreProvider = null,
        private readonly ?McpMarketingProviderInterface $marketingProvider = null,
        private readonly ?McpAmazonProviderInterface $amazonProvider = null,
        private readonly ?McpShopeeProviderInterface $shopeeProvider = null,
    ) {
    }

    public function canWrite(): bool
    {
        return $this->writeProvider !== null;
    }

    public function canMercadoLivre(): bool
    {
        return $this->mercadoLivreProvider !== null;
    }

    /** @return list<array<string, mixed>> */
    public static function mercadoLivreDefinitions(bool $includeWrite = true): array
    {
        $company = ['company_id' => ['type' => 'integer', 'minimum' => 1]];
        $specs = [
            ['mercadolivre_status', 'Returns the connected Mercado Livre status without exposing tokens.', $company, ['company_id']],
            ['mercadolivre_get_current_user', 'Reads the connected Mercado Livre seller identity.', $company, ['company_id']],
            ['mercadolivre_search_items', 'Lists item ids for the connected seller with offset pagination.', $company + ['offset' => ['type' => 'integer', 'minimum' => 0], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]], ['company_id']],
            ['mercadolivre_get_item', 'Reads a Mercado Livre listing by item id.', $company + ['item_id' => ['type' => 'string', 'minLength' => 1]], ['company_id', 'item_id']],
            ['mercadolivre_get_item_description', 'Reads a Mercado Livre listing description.', $company + ['item_id' => ['type' => 'string', 'minLength' => 1]], ['company_id', 'item_id']],
            ['mercadolivre_get_category', 'Reads Mercado Livre category metadata.', $company + ['category_id' => ['type' => 'string', 'minLength' => 1]], ['company_id', 'category_id']],
            ['mercadolivre_get_order', 'Reads an order visible to the connected seller.', $company + ['order_id' => ['type' => 'string', 'minLength' => 1]], ['company_id', 'order_id']],
            ['mercadolivre_search_orders', 'Lists recent Mercado Livre orders for the connected seller.', $company + ['offset' => ['type' => 'integer', 'minimum' => 0], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50], 'status' => ['type' => 'string']], ['company_id']],
            ['mercadolivre_get_item_clips', 'Lists the clips (short vertical videos) of a Mercado Livre listing with moderation status per site. Check it 24-48h after mercadolivre_upload_item_clip.', $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.']], ['company_id', 'item_id']],
            ['mercadolivre_get_category_attributes', 'Reads the attributes of a Mercado Livre category (required/optional, allowed values, units). Read it before mercadolivre_create_item.', $company + ['category_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Leaf category id, e.g. MLB1234.']], ['company_id', 'category_id']],
        ];
        $definitions = [];
        foreach ($specs as [$name, $description, $properties, $required]) {
            $definitions[] = ['name' => $name, 'description' => $description, 'inputSchema' => [
                'type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false,
            ]];
        }
        if ($includeWrite) {
            array_push($definitions, ...self::mercadoLivreWriteDefinitions($company));
        }
        return $definitions;
    }

    /** @return list<string> */
    public static function mercadoLivreToolNames(): array
    {
        return array_column(self::mercadoLivreDefinitions(true), 'name');
    }

    /**
     * Every built-in tool that changes data. Used by McpServerService for the
     * read-only switch and the OAuth mcp:write scope gate.
     *
     * @return list<string>
     */
    public static function writeToolNames(): array
    {
        return array_values(array_unique([
            'write_business_data', 'linkedin_create_post', 'linkedin_create_organization_post',
            'marketing_ads_pause', 'marketing_ads_resume', 'marketing_ads_update_budget',
            ...self::MERCADOLIVRE_WRITE_TOOLS,
            ...self::AMAZON_WRITE_TOOLS,
            ...self::SHOPEE_WRITE_TOOLS,
        ]));
    }

    /** @return list<array<string, mixed>> */
    public static function definitions(bool $includeWrites = false): array
    {
        $definitions = [
            [
                'name' => 'list_query_datasets',
                'description' => 'Lists business data areas available to this authenticated user.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false],
            ],
            [
                'name' => 'query_business_data',
                'description' => 'Retrieve complete business records and relationships allowed for the authenticated user. Orders, sales, and invoices include linked counterparties and their details; linked people are returned only when authorized through an in-scope order/invoice or an enabled people_link. Use record_id to retrieve a specific order (for example an order number) while the API still applies securityFilter and company scope. Use limit and offset to page through all rows until has_more is false. Set from/to for time-based questions. Set aggregate=true for database-computed summaries. Every query is restricted to companies this user can access in the current tenant; API keys, passwords, credentials, tokens, and charge capabilities are removed.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'dataset' => ['type' => 'string', 'enum' => self::DATASETS],
                        'from' => ['type' => 'string', 'description' => 'Optional inclusive start date (YYYY-MM-DD).'],
                        'to' => ['type' => 'string', 'description' => 'Optional inclusive end date (YYYY-MM-DD).'],
                        'company_id' => ['type' => 'integer', 'minimum' => 1],
                        'company_role' => ['type' => 'string', 'enum' => ['customer', 'supplier', 'payer', 'receiver']],
                        'record_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Exact record ID filter, especially useful for looking up a specific order or invoice. It never bypasses company or security filters.'],
                        'aggregate' => ['type' => 'boolean', 'description' => 'Return database-computed counts and applicable sums instead of individual rows.'],
                        'group_by' => [
                            'type' => 'array',
                            'description' => 'Optional grouping for aggregate results. Supported dimensions depend on the dataset: day, month, type, company_id, product, wallet, active, status, or queue.',
                            'items' => ['type' => 'string', 'enum' => ['day', 'month', 'type', 'company_id', 'product', 'wallet', 'active', 'status', 'queue']],
                            'uniqueItems' => true,
                            'maxItems' => 3,
                        ],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                        'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Pagination offset. Continue increasing it by limit while has_more is true.'],
                    ],
                    'required' => ['dataset'],
                    'additionalProperties' => false,
                ],
            ],
        ];

        if ($includeWrites) {
            $definitions[] = [
                'name' => 'write_business_data',
                'description' => 'Create or update company device configuration, products, or purchase, sale, and transfer orders for a company the authenticated user is authorized to manage. Database stock triggers process order changes. The API applies its normal security and business rules.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'operation' => ['type' => 'string', 'enum' => ['upsert_company_config', 'create_product', 'update_product', 'create_stock_order']],
                        'company_id' => ['type' => 'integer', 'minimum' => 1],
                        'record_id' => ['type' => 'integer', 'minimum' => 1],
                        'payload' => [
                            'type' => 'object',
                            'description' => 'For upsert_company_config: config_key=devices and config_value object. For create_product/update_product: only product, sku, type, price, productCondition, description, active and productUnitId. For create_stock_order: order_type (purchase/sale/transfer), partner_id for purchase/sale, destination_company_id for transfer, and items with product_id, positive quantity and, for transfer, in_inventory_id/out_inventory_id.',
                            'properties' => [
                                'config_key' => ['type' => 'string', 'enum' => ['devices']],
                                'config_value' => ['type' => 'object'],
                                'product' => ['type' => 'string'],
                                'sku' => ['type' => 'string'],
                                'type' => ['type' => 'string'],
                                'price' => ['type' => 'number', 'minimum' => 0],
                                'productCondition' => ['type' => 'string'],
                                'description' => ['type' => 'string'],
                                'active' => ['type' => 'boolean'],
                                'productUnitId' => ['type' => 'integer', 'minimum' => 1],
                                'order_type' => ['type' => 'string', 'enum' => ['purchase', 'sale', 'transfer']],
                                'partner_id' => ['type' => 'integer', 'minimum' => 1],
                                'destination_company_id' => ['type' => 'integer', 'minimum' => 1],
                                'items' => [
                                    'type' => 'array',
                                    'minItems' => 1,
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'product_id' => ['type' => 'integer', 'minimum' => 1],
                                            'quantity' => ['type' => 'number', 'exclusiveMinimum' => 0],
                                            'comment' => ['type' => 'string'],
                                            'in_inventory_id' => ['type' => 'integer', 'minimum' => 1],
                                            'out_inventory_id' => ['type' => 'integer', 'minimum' => 1],
                                        ],
                                        'required' => ['product_id', 'quantity'],
                                        'additionalProperties' => false,
                                    ],
                                ],
                            ],
                            'additionalProperties' => false,
                        ],
                    ],
                    'required' => ['operation', 'company_id', 'payload'],
                    'additionalProperties' => false,
                ],
            ];
        }

        return $definitions;
    }


    public function call(string $name, array $arguments): array
    {
        return match ($name) {
            'list_query_datasets' => $this->listDatasets(),
            'query_business_data' => $this->queryBusinessData($arguments),
            'write_business_data' => $this->writeBusinessData($arguments),
            'linkedin_status' => $this->linkedinStatus($arguments),
            'linkedin_create_post' => $this->linkedinCreatePost($arguments),
            'linkedin_capabilities' => $this->linkedinCapabilities($arguments),
            'linkedin_get_profile' => $this->linkedinGetProfile($arguments),
            'linkedin_list_organizations' => $this->linkedinListOrganizations($arguments),
            'linkedin_create_organization_post' => $this->linkedinCreateOrganizationPost($arguments),
            'mercadolivre_status' => $this->mercadoLivreStatus($arguments),
            'mercadolivre_get_current_user' => $this->mercadoLivreSimpleCall($arguments, fn (int $id): array => $this->mercadoLivre()->getCurrentUser($id)),
            'mercadolivre_search_items' => $this->mercadoLivreSearchItems($arguments),
            'mercadolivre_get_item' => $this->mercadoLivreResource($arguments, 'item_id', fn (int $id, string $key): array => $this->mercadoLivre()->getItem($id, $key)),
            'mercadolivre_get_item_description' => $this->mercadoLivreResource($arguments, 'item_id', fn (int $id, string $key): array => $this->mercadoLivre()->getItemDescription($id, $key)),
            'mercadolivre_get_category' => $this->mercadoLivreResource($arguments, 'category_id', fn (int $id, string $key): array => $this->mercadoLivre()->getCategory($id, $key)),
            'mercadolivre_get_order' => $this->mercadoLivreResource($arguments, 'order_id', fn (int $id, string $key): array => $this->mercadoLivre()->getOrder($id, $key)),
            'mercadolivre_search_orders' => $this->mercadoLivreSearchOrders($arguments),
            'mercadolivre_import_orders' => $this->mercadoLivreImportOrders($arguments),
            'mercadolivre_import_products' => $this->mercadoLivreImportProducts($arguments),
            'mercadolivre_get_category_attributes' => $this->mercadoLivreResource($arguments, 'category_id', fn (int $id, string $key): array => $this->mercadoLivre()->getCategoryAttributes($id, $this->mercadoLivreId($key, 'category_id'))),
            'mercadolivre_create_item' => $this->mercadoLivreCreateItem($arguments),
            'mercadolivre_update_item' => $this->mercadoLivreUpdateItem($arguments),
            'mercadolivre_update_item_description' => $this->mercadoLivreUpdateItemDescription($arguments),
            'mercadolivre_update_item_status' => $this->mercadoLivreUpdateItemStatus($arguments),
            'mercadolivre_sync_item' => $this->mercadoLivreResource($arguments, 'item_id', fn (int $id, string $key): array => $this->mercadoLivre()->syncItem($id, $this->mercadoLivreId($key, 'item_id'))),
            'mercadolivre_get_item_clips' => $this->mercadoLivreResource($arguments, 'item_id', fn (int $id, string $key): array => $this->mercadoLivre()->getItemClips($id, $this->mercadoLivreId($key, 'item_id'))),
            'mercadolivre_upload_item_clip' => $this->mercadoLivreUploadItemClip($arguments),
            'marketing_connect_status' => $this->marketing()->connectStatus($this->marketingCompanyId($arguments)),
            'marketing_ga4_report' => $this->marketing()->ga4Report($this->marketingCompanyId($arguments), $this->marketingReportArgs($arguments)),
            'marketing_ads_campaigns' => $this->marketing()->adsCampaigns($this->marketingCompanyId($arguments)),
            'marketing_ads_report' => $this->marketing()->adsReport($this->marketingCompanyId($arguments), $this->marketingReportArgs($arguments)),
            'marketing_adsense_report' => $this->marketing()->adsenseReport($this->marketingCompanyId($arguments), $this->marketingReportArgs($arguments)),
            'marketing_search_console_report' => $this->marketing()->searchConsoleReport($this->marketingCompanyId($arguments), $this->marketingReportArgs($arguments)),
            'marketing_ads_pause' => $this->marketing()->adsPause($this->marketingCompanyId($arguments), $this->marketingCampaignId($arguments)),
            'marketing_ads_resume' => $this->marketing()->adsResume($this->marketingCompanyId($arguments), $this->marketingCampaignId($arguments)),
            'marketing_ads_update_budget' => $this->marketing()->adsUpdateBudget(
                $this->marketingCompanyId($arguments),
                $this->marketingCampaignId($arguments),
                $this->marketingAmountMicros($arguments),
                (bool) ($arguments['force'] ?? false),
            ),
            default => match (true) {
                str_starts_with($name, 'amazon_') => $this->callAmazon($name, $arguments),
                str_starts_with($name, 'shopee_') => $this->callShopee($name, $arguments),
                default => throw new \InvalidArgumentException('Unknown business data tool'),
            },
        };
    }

    /** @param array<string, mixed> $arguments
     *  @return array<string, mixed>
     */
    private function mercadoLivre(): McpMercadoLivreProviderInterface
    {
        return $this->mercadoLivreProvider ?? throw new \RuntimeException('Mercado Livre tools are not configured');
    }

    private function mercadoLivreCompanyId(array $arguments): int
    {
        $id = $arguments['company_id'] ?? null;
        if (!is_int($id) || $id < 1) {
            throw new \InvalidArgumentException('company_id is required');
        }
        return $id;
    }

    private function mercadoLivreStatus(array $arguments): array
    {
        return $this->mercadoLivre()->getStatus($this->mercadoLivreCompanyId($arguments));
    }

    private function mercadoLivreSimpleCall(array $arguments, callable $callback): array
    {
        return $callback($this->mercadoLivreCompanyId($arguments));
    }

    private function mercadoLivreResource(array $arguments, string $field, callable $callback): array
    {
        $id = $arguments[$field] ?? null;
        if (!is_string($id) || trim($id) === '' || strlen($id) > 128) {
            throw new \InvalidArgumentException($field . ' is required');
        }
        return $callback($this->mercadoLivreCompanyId($arguments), trim($id));
    }

    private function mercadoLivreSearchItems(array $arguments): array
    {
        $offset = $arguments['offset'] ?? 0;
        $limit = $arguments['limit'] ?? 50;
        if (!is_int($offset) || $offset < 0 || !is_int($limit) || $limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('offset/limit are invalid');
        }
        return $this->mercadoLivre()->searchItems($this->mercadoLivreCompanyId($arguments), $offset, $limit);
    }

    private function mercadoLivreSearchOrders(array $arguments): array
    {
        $offset = isset($arguments['offset']) && is_int($arguments['offset']) ? $arguments['offset'] : 0;
        $limit = isset($arguments['limit']) && is_int($arguments['limit']) ? $arguments['limit'] : 50;
        $status = isset($arguments['status']) && is_string($arguments['status']) ? $arguments['status'] : null;

        return $this->mercadoLivre()->searchOrders($this->mercadoLivreCompanyId($arguments), $offset, $limit, $status);
    }

    private function mercadoLivreId(string $value, string $field): string
    {
        if (preg_match(self::MERCADOLIVRE_ID_PATTERN, $value) !== 1) {
            throw new \InvalidArgumentException($field . ' must look like MLB1234567890');
        }

        return $value;
    }

    private function mercadoLivreItemId(array $arguments): string
    {
        $id = $arguments['item_id'] ?? null;
        if (!is_string($id)) {
            throw new \InvalidArgumentException('item_id is required');
        }

        return $this->mercadoLivreId(trim($id), 'item_id');
    }

    private function writeBusinessData(array $arguments): array
    {
        $operation = $arguments['operation'] ?? null;
        $companyId = $arguments['company_id'] ?? null;
        $payload = $arguments['payload'] ?? null;
        if (!is_string($operation) || !in_array($operation, ['upsert_company_config', 'create_product', 'update_product', 'create_stock_order'], true)) {
            throw new \InvalidArgumentException('Unsupported write operation');
        }

        if (!is_int($companyId) || $companyId < 1 || !is_array($payload)) {
            throw new \InvalidArgumentException('company_id and payload are required');
        }
        if ($operation === 'update_product' && (!is_int($arguments['record_id'] ?? null) || $arguments['record_id'] < 1)) {
            throw new \InvalidArgumentException('record_id is required for update_product');
        }
        if ($this->writeProvider === null) {
            throw new \RuntimeException('Write operations are not configured');
        }

        return $this->writeProvider->write($operation, $arguments);
    }

    /** @return array{datasets: list<array{name: string, description: string}>} */
    private function listDatasets(): array
    {
        return ['datasets' => $this->provider()->getDatasets()];
    }

    /** @param array<string, mixed> $arguments
     *  @return array<string, mixed>
     */
    private function queryBusinessData(array $arguments): array
    {
        $dataset = $arguments['dataset'] ?? null;
        if (!is_string($dataset) || !in_array($dataset, self::DATASETS, true)) {
            throw new \InvalidArgumentException('Unsupported dataset');
        }

        foreach (['from', 'to'] as $dateKey) {
            if (!isset($arguments[$dateKey])) {
                continue;
            }
            if (!is_string($arguments[$dateKey]) || preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $arguments[$dateKey]) !== 1) {
                throw new \InvalidArgumentException('Dates must use YYYY-MM-DD format');
            }
            [$year, $month, $day] = array_map('intval', explode('-', $arguments[$dateKey]));
            if (!checkdate($month, $day, $year)) {
                throw new \InvalidArgumentException('Date is not a valid calendar date');
            }
        }

        $companyId = $arguments['company_id'] ?? null;
        if ($companyId !== null && (!is_int($companyId) || $companyId < 1)) {
            throw new \InvalidArgumentException('company_id must be a positive integer');
        }

        $recordId = $arguments['record_id'] ?? null;
        if ($recordId !== null && (!is_int($recordId) || $recordId < 1)) {
            throw new \InvalidArgumentException('record_id must be a positive integer');
        }
        if ($recordId !== null && !in_array($dataset, ['sales', 'orders', 'invoices', 'products'], true)) {
            throw new \InvalidArgumentException('record_id is not supported for this dataset');
        }

        $companyRole = $arguments['company_role'] ?? null;
        if ($companyRole !== null && !in_array($companyRole, ['customer', 'supplier', 'payer', 'receiver'], true)) {
            throw new \InvalidArgumentException('Unsupported company_role');
        }
        if ($companyRole !== null && $companyId === null) {
            throw new \InvalidArgumentException('company_id is required when company_role is set');
        }
        if ((in_array($dataset, ['sales', 'orders'], true) && in_array($companyRole, ['payer', 'receiver'], true))
            || ($dataset === 'invoices' && in_array($companyRole, ['customer', 'supplier'], true))
            || (in_array($dataset, ['products', 'inventory', 'wallets', 'employees', 'clients', 'suppliers', 'salespeople', 'commissions', 'configs', 'devices', 'displays'], true)
                && ($companyRole !== null || isset($arguments['from']) || isset($arguments['to'])))) {
            throw new \InvalidArgumentException('These filters are not supported for this dataset');
        }

        $aggregate = $arguments['aggregate'] ?? false;
        if (!is_bool($aggregate)) {
            throw new \InvalidArgumentException('aggregate must be a boolean');
        }
        $groupBy = $arguments['group_by'] ?? [];
        if (!is_array($groupBy) || array_filter($groupBy, static fn (mixed $dimension): bool => !is_string($dimension)) !== []) {
            throw new \InvalidArgumentException('group_by must be a list of dimensions');
        }
        $groupBy = array_values(array_unique($groupBy));
        $aggregatable = [
            'sales', 'orders', 'invoices', 'products', 'inventory', 'wallets',
            'employees', 'clients', 'suppliers', 'salespeople', 'configs', 'devices', 'displays', 'production_queue',
        ];
        if ($aggregate && !in_array($dataset, $aggregatable, true)) {
            throw new \InvalidArgumentException('Aggregate summaries are not available for this dataset');
        }
        $groupable = match ($dataset) {
            'sales', 'orders', 'invoices' => ['day', 'month', 'type', 'company_id'],
            'products' => ['type', 'active', 'company_id'],
            'inventory' => ['product', 'company_id'],
            'wallets' => ['wallet', 'company_id'],
            'employees', 'clients', 'suppliers', 'salespeople', 'commissions' => ['company_id'],
            'configs' => ['company_id'],
            'devices', 'displays' => ['company_id', 'type'],
            'production_queue' => ['day', 'company_id', 'status', 'queue'],
            default => [],
        };
        if (count($groupBy) > 3 || array_diff($groupBy, $groupable) !== []) {
            throw new \InvalidArgumentException('Unsupported grouping dimension for this dataset');
        }
        if ($groupBy !== [] && !$aggregate) {
            throw new \InvalidArgumentException('group_by requires aggregate=true');
        }

        $limit = $arguments['limit'] ?? 50;
        if (!is_int($limit) || $limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('limit must be between 1 and 100');
        }
        $offset = $arguments['offset'] ?? 0;
        if (!is_int($offset) || $offset < 0 || $offset > 1000000) {
            throw new \InvalidArgumentException('offset must be between 0 and 1000000');
        }

        $rows = $this->provider()->query($dataset, [
            'from' => $arguments['from'] ?? null,
            'to' => $arguments['to'] ?? null,
            'company_id' => $companyId,
            'company_role' => $companyRole,
            'record_id' => $recordId,
            'aggregate' => $aggregate,
            'group_by' => $groupBy,
            'limit' => $limit,
            'offset' => $offset,
        ]);

        if ($aggregate) {
            if ($groupBy !== []) {
                return ['dataset' => $dataset, 'groups' => $rows, 'group_by' => $groupBy]
                    + ($rows === [] ? ['hint' => 'No rows matched. Confirm the date range and choose an accessible company from list_my_companies.'] : []);
            }
            $summary = $rows[0] ?? ['count' => 0];
            return ['dataset' => $dataset, 'summary' => $summary] + ((int) $summary['count'] === 0
                ? ['hint' => 'No rows matched. Confirm the date range and choose an accessible company from list_my_companies.']
                : []);
        }

        return ['dataset' => $dataset, 'count' => count($rows), 'rows' => $rows, 'limit' => $limit, 'offset' => $offset, 'has_more' => count($rows) === $limit, 'next_offset' => $offset + count($rows)] + ($rows === []
            ? ['hint' => 'No rows matched. Confirm the date range and choose an accessible company from list_my_companies.']
            : []);
    }

    private function provider(): McpReadQueryProviderInterface
    {
        if ($this->provider === null) {
            throw new \RuntimeException('Read query provider is not configured');
        }

        return $this->provider;
    }

}
