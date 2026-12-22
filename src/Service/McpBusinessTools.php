<?php

declare(strict_types=1);

namespace ControleOnline\Service;

final class McpBusinessTools
{
    use McpLinkedInTools;
    use McpAmazonTools;
    use McpMarketingTools;
    use McpShopeeTools;
    /**
     * Mercado Livre tools that change data (remote listings or local records).
     * Over OAuth they require the mcp:write scope (McpServerService).
     */
    public const MERCADOLIVRE_WRITE_TOOLS = [
        'mercadolivre_import_orders', 'mercadolivre_import_products',
        'mercadolivre_create_item', 'mercadolivre_update_item', 'mercadolivre_update_item_description',
        'mercadolivre_update_item_status', 'mercadolivre_sync_item', 'mercadolivre_upload_item_clip',
        'mercadolivre_set_pricing_automation', 'mercadolivre_optin_catalog_listing',
        'mercadolivre_add_item_to_promotion', 'mercadolivre_remove_item_from_promotion', 'mercadolivre_create_seller_campaign',
        'mercadolivre_update_ads_campaign', 'mercadolivre_sync_full_replenishment',
        'mercadolivre_answer_question', 'mercadolivre_block_question_buyer', 'mercadolivre_unblock_question_buyer', 'mercadolivre_send_pack_message',
        'mercadolivre_send_claim_message', 'mercadolivre_open_claim_dispute', 'mercadolivre_refund_claim', 'mercadolivre_partial_refund_claim', 'mercadolivre_allow_claim_return', 'mercadolivre_add_claim_shipping_evidence', 'mercadolivre_review_claim_return',
        'mercadolivre_add_pack_note', 'mercadolivre_get_shipment_label', 'mercadolivre_send_order_feedback', 'mercadolivre_reply_order_feedback',
        'mercadolivre_add_listing_picture', 'mercadolivre_remove_listing_picture', 'mercadolivre_reorder_listing_pictures', 'mercadolivre_add_listing_variation', 'mercadolivre_update_listing_variation', 'mercadolivre_remove_listing_variation', 'mercadolivre_set_listing_attributes', 'mercadolivre_change_listing_type',
        'mercadolivre_retry_notification', 'mercadolivre_reprocess_missed_feeds',
    ];
    /** Decoded clip size cap for the base64 MCP transport (Mercado Livre allows 280 MB via its API). */
    public const MERCADOLIVRE_CLIP_MAX_BYTES = 16 * 1024 * 1024;
    /** Listing fields mercadolivre_update_item may send (status/description have their own tools). */
    public const MERCADOLIVRE_UPDATABLE_FIELDS = [
        'title', 'price', 'available_quantity', 'pictures', 'attributes', 'variations',
        'shipping', 'sale_terms', 'video_id', 'condition', 'seller_custom_field',
    ];
    public const MERCADOLIVRE_PROMOTION_TYPES = ['DEAL', 'MARKETPLACE_CAMPAIGN', 'DOD', 'LIGHTNING', 'VOLUME', 'PRICE_DISCOUNT', 'PRE_NEGOTIATED', 'SELLER_CAMPAIGN', 'SMART', 'PRICE_MATCHING', 'UNHEALTHY_STOCK', 'SELLER_COUPON_CAMPAIGN'];
    public const MERCADOLIVRE_ADS_METRICS = [
        'clicks', 'prints', 'ctr', 'cost', 'cpc', 'acos', 'organic_units_quantity', 'organic_units_amount', 'organic_items_quantity',
        'direct_items_quantity', 'indirect_items_quantity', 'advertising_items_quantity', 'cvr', 'roas', 'sov',
        'direct_units_quantity', 'indirect_units_quantity', 'units_quantity', 'direct_amount', 'indirect_amount', 'total_amount',
        'tacos', 'impression_share', 'top_impression_share', 'lost_impression_share_by_budget', 'lost_impression_share_by_ad_rank', 'acos_benchmark',
    ];
    public const MERCADOLIVRE_FULL_URGENCIES = ['URGENT', 'THIS_WEEK', 'NEXT_WEEK', 'IN_TWO_WEEKS', 'NO_URGENCY'];
    public const MERCADOLIVRE_QUESTION_STATUSES = ['ANSWERED', 'BANNED', 'CLOSED_UNANSWERED', 'DELETED', 'DISABLED', 'UNANSWERED', 'UNDER_REVIEW'];
    public const MERCADOLIVRE_ANSWER_MAX_LENGTH = 2000;
    public const MERCADOLIVRE_MESSAGE_MAX_LENGTH = 350;
    public const MERCADOLIVRE_PACK_NOTE_MAX_LENGTH = 300;
    public const MERCADOLIVRE_FEEDBACK_MAX_LENGTH = 160;
    public const MERCADOLIVRE_FEEDBACK_RATINGS = ['positive', 'neutral', 'negative'];
    public const MERCADOLIVRE_LABEL_TYPES = ['pdf', 'zpl2'];
    public const MERCADOLIVRE_CLAIM_STATUSES = ['opened', 'closed'];
    public const MERCADOLIVRE_CLAIM_TYPES = ['mediations', 'return', 'returns', 'fulfillment', 'ml_case', 'cancel_sale', 'cancel_purchase', 'change', 'service'];
    public const MERCADOLIVRE_CLAIM_STAGES = ['claim', 'dispute', 'recontact', 'stale', 'none'];
    public const MERCADOLIVRE_CLAIM_MESSAGE_MAX_LENGTH = 2000;
    public const MERCADOLIVRE_CLAIM_SHIPPING_METHODS = ['mail', 'entrusted', 'personal_delivery', 'email'];
    public const MERCADOLIVRE_FULL_BANDS = ['0-30', '31-60', '61-90', '91-180', '181-270', '271-365', '366+'];
    private const MERCADOLIVRE_PROMOTION_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{2,63}$/';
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
            ['mercadolivre_get_order_finance', 'Financial result of a Mercado Livre order: invoices linked to it (sale, marketplace fees, courier, cost of goods, packaging), cost per product and the real profit per item and per order, with checks that the items add up. order_id accepts the local order id or the Mercado Livre order id.', $company + ['order_id' => ['type' => 'string', 'minLength' => 1]], ['company_id', 'order_id']],
            ['mercadolivre_get_item_clips', 'Lists the clips (short vertical videos) of a Mercado Livre listing with moderation status per site. Check it 24-48h after mercadolivre_upload_item_clip.', $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.']], ['company_id', 'item_id']],
            ['mercadolivre_get_pricing_automation', 'Reads the Mercado Livre price automation of a listing (GET /pricing-automation/items/{item}/automation and /rules): current rule, minimum and maximum price, and the rules available for the listing. has_automation=false means the listing has none yet.', $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.']], ['company_id', 'item_id']],
            ['mercadolivre_get_price_to_win', 'Reads the catalog competition of a Mercado Livre listing live (GET /items/{item}/price_to_win): status (winning, competing = losing to a competitor, sharing_first_place, or no_data when the listing is outside the catalog or Mercado Livre has no reading: never reported as winning), our price, the price to win, the difference, the best competitor (price, free shipping) and the opportunity/boost conditions. With include_offers=true it also lists the offers of the other sellers of the catalog product. Read-only: it changes no price.', $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.'], 'include_offers' => ['type' => 'boolean', 'default' => false]], ['company_id', 'item_id']],
            ['mercadolivre_list_losing_items', 'Lists the competition of the catalog listings of the company from the stored readings (scheduled sync): counts per status and the listings of the chosen status, by default the ones LOSING to a competitor, biggest gap to win first, with our price, price to win, best competitor, configured minimum price and reading date. refresh=true first reads the listings with the oldest reading (rate limited, up to 60 per call). Never changes a price.', $company + ['status' => ['type' => 'string', 'enum' => ['losing', 'sharing_first_place', 'winning', 'no_data', 'all'], 'default' => 'losing'], 'refresh' => ['type' => 'boolean', 'default' => false], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 100]], ['company_id']],
            ['mercadolivre_get_catalog_eligibility', 'Reads the catalog eligibility of 1 to 20 Mercado Livre listings (GET /items/{item}/catalog_listing_eligibility, or /multiget/catalog_listing_eligibility for several): status READY_FOR_OPTIN (can be opted into the catalog), ALREADY_OPTED_IN, COMPETING, PRODUCT_INACTIVE, NOT_ELIGIBLE, CLOSED or unknown (never reported as eligible), per variation when the listing has variations, with counts per status. Read-only. Use it before mercadolivre_optin_catalog_listing.', $company + ['item_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 20, 'items' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$'], 'description' => 'Mercado Livre item ids, e.g. MLB1234567890.']], ['company_id', 'item_ids']],
            ['mercadolivre_list_promotions', 'Lists the promotions and campaigns of the Mercado Livre seller (GET /seller-promotions/users/{user_id}): id, type (DEAL, SELLER_CAMPAIGN, MARKETPLACE_CAMPAIGN, SMART, ...), status, name and dates, with counts per type and status. Read-only.', $company, ['company_id']],
            ['mercadolivre_get_promotion', 'Reads one promotion (GET /seller-promotions/promotions/{id}) and, with include_items=true, its items (…/items; status=candidate lists the eligible items) with price, reference price and credibility range. Page with search_after from paging. Read-only.', $company + ['promotion_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9][A-Za-z0-9_-]{2,63}$', 'description' => 'Promotion id, e.g. P-MLB1806015 or C-MLB14160.'], 'promotion_type' => ['type' => 'string', 'enum' => self::MERCADOLIVRE_PROMOTION_TYPES], 'include_items' => ['type' => 'boolean', 'default' => true], 'status' => ['type' => 'string', 'pattern' => '^[a-z_]{3,30}$', 'description' => 'Item status filter, e.g. candidate, started, pending.'], 'item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 50], 'search_after' => ['type' => 'string', 'maxLength' => 600]], ['company_id', 'promotion_id', 'promotion_type']],
            ['mercadolivre_get_item_promotions', 'Reads the promotions of one Mercado Livre listing (GET /seller-promotions/items/{item}): status per promotion (candidate = can join), current price, reference price (original_price) and the credibility range (min, maximum credible and suggested price) Mercado Livre accepts. Read it before mercadolivre_add_item_to_promotion. Read-only.', $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.']], ['company_id', 'item_id']],
            ['mercadolivre_list_ads_advertisers', 'Lists the Product Ads advertisers of the Mercado Livre account (GET /advertising/advertisers?product_id=PADS): advertiser_id, site_id, names. A 404 "No permissions" means Product Ads is not enabled (Mercado Livre > Meu perfil > Publicidade). Read-only.', $company, ['company_id']],
            ['mercadolivre_list_ads_campaigns', 'Lists the Product Ads campaigns of the advertiser with status, strategy, daily budget, target ROAS and the metrics of the period (spend = cost, ROAS, ACOS, clicks, prints, sales amount, ...); summary=true adds the total of the period. Source: GET /advertising/{site}/advertisers/{id}/product_ads/campaigns/search. Read-only.', $company + ['advertiser_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,20}$', 'description' => 'Product Ads advertiser id; omitted = the MLB advertiser (or the first one).'], 'date_from' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'YYYY-MM-DD, at most 90 days back; default 30 days ago.'], 'date_to' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'YYYY-MM-DD, not in the future; default today.'], 'metrics' => ['type' => 'array', 'maxItems' => 30, 'items' => ['type' => 'string', 'enum' => self::MERCADOLIVRE_ADS_METRICS], 'description' => 'Default: clicks, prints, cost (spend), cpc, ctr, acos, roas, cvr, units_quantity, total_amount.']] + ['status' => ['type' => 'string', 'enum' => ['active', 'paused', 'deleted']], 'summary' => ['type' => 'boolean', 'default' => false], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 50], 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999, 'default' => 0]], ['company_id']],
            ['mercadolivre_get_ads_campaign', 'Reads one Product Ads campaign with the metrics (spend, ROAS, ACOS, impression share, ...) of the period (GET /advertising/{site}/product_ads/campaigns/{id}). Read it before mercadolivre_update_ads_campaign. Read-only.', $company + ['advertiser_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,20}$', 'description' => 'Product Ads advertiser id; omitted = the MLB advertiser (or the first one).'], 'date_from' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'YYYY-MM-DD, at most 90 days back; default 30 days ago.'], 'date_to' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'YYYY-MM-DD, not in the future; default today.'], 'metrics' => ['type' => 'array', 'maxItems' => 30, 'items' => ['type' => 'string', 'enum' => self::MERCADOLIVRE_ADS_METRICS], 'description' => 'Default: clicks, prints, cost (spend), cpc, ctr, acos, roas, cvr, units_quantity, total_amount.']] + ['campaign_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$']], ['company_id', 'campaign_id']],
            ['mercadolivre_list_ads_campaign_ads', 'Lists the ads (ad groups: item, family or catalog) of a Product Ads campaign with their metrics (spend, ROAS, ...) for the period, optionally by status. Source: GET /advertising/{site}/advertisers/{id}/product_ads/ad_groups/search?filters[campaigns]=. Read-only.', $company + ['advertiser_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,20}$', 'description' => 'Product Ads advertiser id; omitted = the MLB advertiser (or the first one).'], 'date_from' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'YYYY-MM-DD, at most 90 days back; default 30 days ago.'], 'date_to' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'YYYY-MM-DD, not in the future; default today.'], 'metrics' => ['type' => 'array', 'maxItems' => 30, 'items' => ['type' => 'string', 'enum' => self::MERCADOLIVRE_ADS_METRICS], 'description' => 'Default: clicks, prints, cost (spend), cpc, ctr, acos, roas, cvr, units_quantity, total_amount.']] + ['campaign_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$'], 'status' => ['type' => 'string', 'pattern' => '^[a-z_]{3,20}$', 'description' => 'e.g. active, paused.'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50], 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999, 'default' => 0]], ['company_id', 'campaign_id']],
            ['mercadolivre_get_full_stock', 'Reads the Mercado Livre Full (fulfillment) stock of a listing (item_id: one inventory_id per variation) or of up to 10 inventory_ids (GET /inventories/{id}/stock/fulfillment): total, available (for sale) and not available (fora de venda: damaged, lost, withdrawal, transfer, internal_process, no_fiscal_coverage, not_supported, with conditions when conditions=true). Full stock is NEVER sellable ERP stock (api-platform-products#75). Read-only.', $company + ['item_id' => ['type' => 'string', 'pattern' => '^ML[A-Z][0-9]{5,15}$'], 'inventory_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 10, 'items' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{4,20}$', 'description' => 'Full inventory_id (GET /items/{id} carries it; one per variation).']], 'conditions' => ['type' => 'boolean', 'default' => true]], ['company_id']],
            ['mercadolivre_list_full_operations', 'Lists the Full stock operations of an inventory_id (inbound_reception = entrada, sale_confirmation/cancelation, sale_return, withdrawal_*, transfer_*, adjustment...) with the available/not available delta and the resulting stock. GET /stock/fulfillment/operations/search: at most 60 days per query, 12 months back, default last 15 days (date_from < date_to). Use scroll from the previous answer for the next page. Read-only.', $company + ['inventory_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{4,20}$', 'description' => 'Full inventory_id (GET /items/{id} carries it; one per variation).'], 'date_from' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$'], 'date_to' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$'], 'type' => ['type' => 'string', 'pattern' => '^[A-Za-z_]{3,40}$', 'description' => 'e.g. inbound_reception, sale_confirmation.'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 100], 'scroll' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9+/=:_-]{1,600}$']], ['company_id', 'inventory_id']],
            ['mercadolivre_get_full_operation', 'Reads one Full stock operation (GET /stock/fulfillment/operations/{id}). Read-only.', $company + ['operation_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$']], ['company_id', 'operation_id']],
            ['mercadolivre_get_full_replenishment', 'Mercado Livre Full replenishment planning: the suggested quantity, shipping urgency (URGENT, THIS_WEEK, NEXT_WEEK...), deadline and frequency, 30-day sales, days out of stock and whether the product is eligible to the AGING benefit (may cover storage charges of aged units). With user_product_id reads one product; without it, a page (20 max) of the seller\'s products by priority (GET /marketplace/fbm/...). Read-only.', $company + ['user_product_id' => ['type' => 'string', 'pattern' => '^(U|MLAU|MLBU|MLMU|MCOU|MLCU)[0-9]{1,10}$'], 'country' => ['type' => 'string', 'pattern' => '^[A-Z]{2}$', 'default' => 'BR'], 'shipping_urgency' => ['type' => 'array', 'maxItems' => 5, 'items' => ['type' => 'string', 'enum' => self::MERCADOLIVRE_FULL_URGENCIES]], 'product_tags' => ['type' => 'array', 'maxItems' => 1, 'items' => ['type' => 'string', 'enum' => ['STAR_PRODUCTS']]], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 20], 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999, 'default' => 0]], ['company_id']],
            ['mercadolivre_get_full_report', 'Full report of a page (20 max) of products: planning (suggestion, urgency, AGING eligibility) + Full stock per inventory_id (available, not available by status, pending-entry ESTIMATE) with totals. Read-only; Full stock never counts as sellable ERP stock.', $company + ['country' => ['type' => 'string', 'pattern' => '^[A-Z]{2}$', 'default' => 'BR'], 'shipping_urgency' => ['type' => 'array', 'maxItems' => 5, 'items' => ['type' => 'string', 'enum' => self::MERCADOLIVRE_FULL_URGENCIES]], 'product_tags' => ['type' => 'array', 'maxItems' => 1, 'items' => ['type' => 'string', 'enum' => ['STAR_PRODUCTS']]], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 20], 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999, 'default' => 0]], ['company_id']],
            ['mercadolivre_get_full_stock_age', 'ESTIMATED age of the available Full stock of an inventory_id by band (0-30, 31-60, 61-90, 91-180, 181-270, 271-365, 366+ days; FIFO over the last 12 months of operations, because Mercado Livre publishes no stock-age API) and, only when rates (R$ per unit per band) are informed, the storage-cost estimate; without rates the cost is null (the tariff is not published by API). Reads up to ~40 pages: use sparingly. Read-only.', $company + ['inventory_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{4,20}$', 'description' => 'Full inventory_id (GET /items/{id} carries it; one per variation).'], 'rates' => ['type' => 'object', 'propertyNames' => ['enum' => self::MERCADOLIVRE_FULL_BANDS], 'additionalProperties' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1000], 'description' => 'Optional R$ per unit per age band, e.g. {"91-180": 1.5, "181-270": 3}.']], ['company_id', 'inventory_id']],
            ['mercadolivre_list_questions', 'Lists the pre-sale questions received by the seller (newest first by default), optionally by status (UNANSWERED = waiting for an answer), listing or buyer. Source: GET /questions/search?seller_id=&api_version=4. Buyer contact data is never returned. Read-only.', $company + ['status' => ['type' => 'string', 'enum' => self::MERCADOLIVRE_QUESTION_STATUSES], 'item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.'], 'from_user_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Buyer user id.'], 'sort' => ['type' => 'string', 'enum' => ['ASC', 'DESC'], 'default' => 'DESC'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 50], 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999, 'default' => 0]], ['company_id']],
            ['mercadolivre_get_question', 'Reads one question with its answer (GET /questions/{id}?api_version=4). Read it before mercadolivre_answer_question. Read-only.', $company + ['question_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$']], ['company_id', 'question_id']],
            ['mercadolivre_list_question_blocklist', 'Lists the buyers blocked from asking questions (GET /users/{seller_id}/questions_blacklist). Read-only.', $company + ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 50], 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 99999, 'default' => 0]], ['company_id']],
            ['mercadolivre_list_unread_messages', 'Lists the post-sale conversations (pack_id) with unread buyer messages and the count of each (GET /messages/unread?role=seller&tag=post_sale). Read-only.', $company, ['company_id']],
            ['mercadolivre_get_pack_messages', 'Reads the post-sale messages of a pack (use the order id when the order has no pack): who wrote (buyer/seller), text, moderation, conversation status and the 350-character limit. Does NOT mark the messages as read (mark_as_read=false). Source: GET /messages/packs/{pack_id}/sellers/{seller_id}?tag=post_sale. Read it before mercadolivre_send_pack_message. Read-only.', $company + ['pack_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50], 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999, 'default' => 0]], ['company_id', 'pack_id']],
            ['mercadolivre_list_claims', 'Lists the claims (reclamações) of the seller as respondent, newest first, optionally by status (opened/closed), type, stage or order/pack. Each claim shows the reason group (PNR = product not received, PDD = different or defective, CS = cancelled purchase), the stage (claim = buyer x seller, dispute = ML mediation) and the seller available_actions with the mandatory ones and their due dates (summary.waiting_seller_action counts those with a mandatory action). Source: GET /post-purchase/v1/claims/search?players.role=respondent&players.user_id=. Buyer personal data is never returned. Read-only.', $company + ['status' => ['type' => 'string', 'enum' => self::MERCADOLIVRE_CLAIM_STATUSES], 'type' => ['type' => 'string', 'enum' => self::MERCADOLIVRE_CLAIM_TYPES], 'stage' => ['type' => 'string', 'enum' => self::MERCADOLIVRE_CLAIM_STAGES], 'order_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$'], 'pack_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Exclusive with order_id.'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 30], 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9899, 'default' => 0]], ['company_id']],
            ['mercadolivre_get_claim', 'Reads one claim: status, type, stage, reason, resolution, the detail (what is wrong, who must act, due date), the seller available_actions (what mercadolivre_* claim writes will accept) and whether it affects the seller reputation. Read it before any claim write. Read-only.', $company + ['claim_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from mercadolivre_list_claims).']], ['company_id', 'claim_id']],
            ['mercadolivre_get_claim_messages', 'Reads the messages exchanged in a claim (sender/receiver role, text, moderation, attachment metadata). Read-only.', $company + ['claim_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from mercadolivre_list_claims).']], ['company_id', 'claim_id']],
            ['mercadolivre_get_claim_evidences', 'Reads the shipping evidence already sent for a claim (receiver personal data is not returned) and whether the seller may still add one. Read-only.', $company + ['claim_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from mercadolivre_list_claims).']], ['company_id', 'claim_id']],
            ['mercadolivre_get_claim_history', 'Reads who did what and when in a claim (actions-history) and its stage/status timeline. Read-only.', $company + ['claim_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from mercadolivre_list_claims).']], ['company_id', 'claim_id']],
            ['mercadolivre_get_claim_resolutions', 'Reads what each side asked for (expected resolutions: refund, product, change_product, return_product, partial_refund and their status) and, when the seller may give one, the partial refund offers (percentages, amounts, recommendations and minimum restrictions). Read it before mercadolivre_partial_refund_claim. Read-only.', $company + ['claim_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from mercadolivre_list_claims).']], ['company_id', 'claim_id']],
            ['mercadolivre_get_claim_return', 'Reads the return (devolução) linked to a claim: status, money status (retained/refunded/available), refund moment, shipments (status, tracking number, destination kind and city), items, the seller reviews and the return shipping cost; and whether the seller may review it (OK or failed). Read-only.', $company + ['claim_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from mercadolivre_list_claims).']], ['company_id', 'claim_id']],
            ['mercadolivre_list_return_reasons', 'Lists the reasons (SRF2..SRF7) a seller may give for a failed return review; SRF2 and SRF4 need evidence. Source: GET /post-purchase/v1/returns/reasons?flow=seller_return_failed. Read-only.', $company + ['claim_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from mercadolivre_list_claims).']], ['company_id', 'claim_id']],
            ['mercadolivre_get_order_payments', 'Payments of an order: status, method, installments, amounts, taxes, shipping cost, marketplace fee and approval date, with the approved total. Buyer and card data are not returned. Source: GET /orders/{id}. Read-only.', $company + ['order_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Mercado Livre order id (from mercadolivre_search_orders).']], ['company_id', 'order_id']],
            ['mercadolivre_get_order_discounts', 'Discounts (campaign, coupon, cashback) that reached an order and who paid each (GET /orders/{id}/discounts). Read-only.', $company + ['order_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Mercado Livre order id (from mercadolivre_search_orders).']], ['company_id', 'order_id']],
            ['mercadolivre_get_order_shipments', 'Shipment ids and type (forward/return) of an order, with the order status, cancel detail, pack and shipping ids and no buyer personal data (GET /orders/{id}/shipments). Read-only.', $company + ['order_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Mercado Livre order id (from mercadolivre_search_orders).']], ['company_id', 'order_id']],
            ['mercadolivre_get_order_feedback', 'Feedback of an order: the one the seller gave (sale) and the one the buyer gave (purchase), with rating, fulfilled, reason, message and reply (GET /orders/{id}/feedback). Read-only.', $company + ['order_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Mercado Livre order id (from mercadolivre_search_orders).']], ['company_id', 'order_id']],
            ['mercadolivre_get_pack', 'Reads a pack (cart): status, the orders that share it and its shipment (GET /packs/{id}). Read-only.', $company + ['pack_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Pack id (the order pack_id; for an order without pack, the order id).']], ['company_id', 'pack_id']],
            ['mercadolivre_list_pack_notes', 'Lists the private notes of a pack (who wrote: seller, collaborator, integrator) (GET /packs/{id}/notes). Read-only.', $company + ['pack_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Pack id (the order pack_id; for an order without pack, the order id).']], ['company_id', 'pack_id']],
            ['mercadolivre_get_shipment', 'Reads a shipment of the seller: status/substatus, mode, logistic type, tracking, handling limit, estimated delivery, shipping cost and the destination city/state only (no recipient name, phone or street). Source: GET /shipments/{id}. Read-only.', $company + ['shipment_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Shipment id (the order shipping_id).']], ['company_id', 'shipment_id']],
            ['mercadolivre_list_pending_shipments', 'Lists the shipments that still leave from the seller (Flex, agency, collection; never Full nor returns): mode, handling limit, printed/packed state, products to pack, and how many wait for Mercado Livre to release the label. Reuses the label routine of the packing display. refresh=true asks Mercado Livre for the current shipment state first (slower). Read-only.', $company + ['refresh' => ['type' => 'boolean', 'default' => False, 'description' => 'Read the shipment state again from Mercado Livre before listing.']], ['company_id']],
            ['mercadolivre_list_billing_periods', 'Lists the monthly billing periods of Mercado Livre (amount, status, dates), newest first (GET /billing/integration/monthly/periods?group=ML&document_type=BILL). Mercado Livre limits this to about 5 calls per minute. Read-only.', $company + ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 24, 'default' => 12], 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000]], ['company_id']],
            ['mercadolivre_get_billing_payments', 'Payments and releases applied in a billing period (payment id, date, type, method, status, amount, amount in this period, remaining). Use the period key of mercadolivre_list_billing_periods. Source: GET /billing/integration/periods/key/{key}/group/ML/payment/details. Read-only.', $company + ['period_key' => ['type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', 'description' => 'Period key (AAAA-MM-DD) from mercadolivre_list_billing_periods.'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50], 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000]], ['company_id', 'period_key']],
            ['mercadolivre_get_billing_payment_charges', 'Charges and taxes that a billing payment settled (reconciliation): detail id, description, date and the amount applied, with the associated total. Source: GET /billing/integration/payment/{payment_id}/charges. Read-only.', $company + ['payment_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{1,40}$', 'description' => 'payment_id from mercadolivre_get_billing_payments.'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 100], 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000]], ['company_id', 'payment_id']],
            ['mercadolivre_get_listings_batch', 'Reads 1 to 20 listings of the seller in one call (GET /items?ids=): status, sub_status, tags, price, stock, sold, listing type, health and counts of pictures, variations and attributes. include=quality adds the quality score and level and include=visits the lifetime visits of each. Other sellers\' listings come back in not_found. Read-only.', $company + ['item_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 20, 'items' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$']], 'include' => ['type' => 'array', 'maxItems' => 2, 'items' => ['type' => 'string', 'enum' => ['quality', 'visits']]]], ['company_id', 'item_ids']],
            ['mercadolivre_get_listing_variations', 'Variations of a listing: id, price, stock, sold, SKU, attribute combinations (e.g. color/size) and picture ids, with the attributes the listing varies by and the stock/sold totals. Read-only.', $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.']], ['company_id', 'item_id']],
            ['mercadolivre_get_listing_pictures', 'Pictures of a listing in order (id, url, size), the category limit (max_pictures_per_item) and which variations use each picture. Read-only.', $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.']], ['company_id', 'item_id']],
            ['mercadolivre_get_listing_attributes', 'Attributes of a listing and the required attributes of its category that are still empty (missing_required; conditionally required ones apart). Variation attributes of listings with variations are not counted as missing. Read-only.', $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.']], ['company_id', 'item_id']],
            ['mercadolivre_get_listing_quality', 'Quality of a listing (GET /item/{id}/performance, which replaces the discontinued /health): score, level, buckets (pictures, title, technical specs, offer...) and the pending actions with the rule, progress and what to do. available=false when Mercado Livre has no calculation yet. Read-only.', $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.']], ['company_id', 'item_id']],
            ['mercadolivre_get_listing_infractions', 'Infractions history of the seller (GET /moderations/infractions/{user_id}), optionally of one listing and period: date, element, subgroup (PQT picture quality, DESC unusual price, DOMAIN category, DUPLIS duplicates, LINKS contact data...), reason and remedy in Portuguese. Read-only.', $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.'], 'since' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$'], 'until' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 20], 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000]], ['company_id']],
            ['mercadolivre_get_listing_moderation', 'Active moderation of a listing (GET /moderations/last_moderation/{id}-ITM): filter name, reason, remedy (what to fix) and the evidence (picture id, category), with the listing status and sub_status. moderated=false when none. Read-only.', $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.']], ['company_id', 'item_id']],
            ['mercadolivre_get_listing_types', 'Current listing type of a listing and the types Mercado Livre allows now: available, upgrades and downgrades. Use it before mercadolivre_change_listing_type. Read-only.', $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.']], ['company_id', 'item_id']],
            ['mercadolivre_get_listing_visits', 'Visits of a listing per day in a window (last 1 to 150 days, optionally ending at a date) plus the lifetime total. Read-only.', $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.'], 'last' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 150, 'default' => 30], 'ending' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$']], ['company_id', 'item_id']],
            ['mercadolivre_get_notification_topics', 'Notification (webhook) topics of Mercado Livre: each one with its group, how the integration handles it (sync = local copy refreshed, attention = may need the seller, info, archive), the MCP tool that reads the news, how many events arrived in the last days by status and whether the topic is recommended. Also says where to subscribe the topics: that is a setting of the application in the Mercado Livre panel (no API). Read-only.', $company + ['days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 30, 'default' => 7]], ['company_id']],
            ['mercadolivre_list_notifications', 'Notifications (webhook events) received, newest first, from the integration queue: topic, actions, resource, status (queued|processing|processed|error; pending = not processed), what the system did (summary), whether it needs the seller (attention=true: unanswered question, new message, claim with seller action, promotion candidate) and which tool opens it (tool + tool_args). Filter by topic, status, attention_only and since. Use it as the inbox of what happened in Mercado Livre. Read-only.', $company + ['topic' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{3,40}$', 'description' => 'Notification topic, e.g. orders_v2, questions, post_purchase, items_prices (see mercadolivre_get_notification_topics).'], 'status' => ['type' => 'string', 'enum' => ['queued', 'processing', 'processed', 'error', 'pending']], 'attention_only' => ['type' => 'boolean', 'default' => False], 'since' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 30], 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0]], ['company_id']],
            ['mercadolivre_get_notification', 'One notification event with the reaction of the system (summary, attention, detail, tool to open it). Read-only.', $company + ['event_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,18}$', 'description' => 'Event id (from mercadolivre_list_notifications).']], ['company_id', 'event_id']],
            ['mercadolivre_get_missed_feeds', 'Notifications Mercado Livre could not deliver (no HTTP 200 after 8 tries; GET /missed_feeds?app_id=, kept only 2 days), optionally of one topic. Read-only; use mercadolivre_reprocess_missed_feeds to process them.', $company + ['topic' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{3,40}$', 'description' => 'Notification topic, e.g. orders_v2, questions, post_purchase, items_prices (see mercadolivre_get_notification_topics).'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 50], 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0]], ['company_id']],
            ['mercadolivre_get_category_attributes', 'Reads the attributes of a Mercado Livre category (required/optional, allowed values, units). Read it before mercadolivre_create_item.', $company + ['category_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Leaf category id, e.g. MLB1234.']], ['company_id', 'category_id']],
        ];
        $definitions = [];
        foreach ($specs as [$name, $description, $properties, $required]) {
            $definitions[] = ['name' => $name, 'description' => $description, 'inputSchema' => [
                'type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false,
            ]];
        }
        if ($includeWrite) {
            $definitions[] = ['name' => 'mercadolivre_import_orders',
                'description' => 'Imports recent Mercado Livre seller orders into local Order records. Skips already imported ids.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + [
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    'status' => ['type' => 'string'],
                ], 'required' => ['company_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_import_products',
                'description' => 'Imports or updates products from the connected Mercado Livre seller into the selected local showcase. Does not publish or edit remote listings.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + [
                    'showcase_id' => ['type' => 'integer', 'minimum' => 1],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                ], 'required' => ['company_id', 'showcase_id'], 'additionalProperties' => false]];
            $itemId = ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.']];
            $definitions[] = ['name' => 'mercadolivre_create_item',
                'description' => 'Creates a Mercado Livre listing for the connected seller (POST /items). Safe defaults: pause_after_create=true pauses the listing right after creation and reports the final status; validate_only=true only validates the payload with /items/validate and creates nothing. A listing whose seller_custom_field (SKU) already exists for this seller is refused and the existing item id is returned (never duplicates). Read mercadolivre_get_category_attributes first. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + [
                    'item' => ['type' => 'object', 'minProperties' => 1,
                        'description' => 'Complete Mercado Livre item payload as documented for POST /items: title (or family_name for user-product categories, e.g. MLB3843, which forbid title: when family_name is present title is removed before sending), category_id, price, currency_id (BRL), available_quantity, buying_mode (buy_it_now), listing_type_id, condition, pictures [{source}], attributes [{id, value_name|value_id}], optional variations, shipping, sale_terms and seller_custom_field (SKU). The description is not part of this payload: use mercadolivre_update_item_description after creating.'],
                    'validate_only' => ['type' => 'boolean', 'default' => false, 'description' => 'true: only validate (POST /items/validate), nothing is published.'],
                    'pause_after_create' => ['type' => 'boolean', 'default' => true, 'description' => 'true (default): pause the listing immediately after creation so it is not sold before review.'],
                ], 'required' => ['company_id', 'item'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_update_item',
                'description' => 'Updates fields of an existing Mercado Livre listing (PUT /items/{id}). Only the given fields change. Allowed fields: ' . implode(', ', self::MERCADOLIVRE_UPDATABLE_FIELDS) . '. Use mercadolivre_update_item_status for status and mercadolivre_update_item_description for the description. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + $itemId + [
                    'fields' => ['type' => 'object', 'minProperties' => 1,
                        'properties' => [
                            'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                            'price' => ['type' => 'number', 'exclusiveMinimum' => 0],
                            'available_quantity' => ['type' => 'integer', 'minimum' => 0],
                            'pictures' => ['type' => 'array', 'items' => ['type' => 'object']],
                            'attributes' => ['type' => 'array', 'items' => ['type' => 'object']],
                            'variations' => ['type' => 'array', 'items' => ['type' => 'object']],
                            'shipping' => ['type' => 'object'],
                            'sale_terms' => ['type' => 'array', 'items' => ['type' => 'object']],
                            'video_id' => ['type' => 'string'],
                            'condition' => ['type' => 'string', 'enum' => ['new', 'used', 'not_specified']],
                            'seller_custom_field' => ['type' => 'string', 'maxLength' => 255],
                        ],
                        'additionalProperties' => false],
                ], 'required' => ['company_id', 'item_id', 'fields'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_update_item_description',
                'description' => 'Replaces the plain-text description of a Mercado Livre listing (PUT /items/{id}/description). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + $itemId + [
                    'plain_text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 50000],
                ], 'required' => ['company_id', 'item_id', 'plain_text'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_update_item_status',
                'description' => 'Pauses, reactivates or closes a Mercado Livre listing. Closing is permanent on Mercado Livre and requires confirm_close=true. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + $itemId + [
                    'status' => ['type' => 'string', 'enum' => ['active', 'paused', 'closed']],
                    'confirm_close' => ['type' => 'boolean', 'default' => false],
                ], 'required' => ['company_id', 'item_id', 'status'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_set_pricing_automation',
                'description' => 'Sets the minimum (and maximum) price of the Mercado Livre price automation of a listing: updates the existing automation (PUT) or creates it (POST) with the rule given or the one Mercado Livre offers (INT / INT_EXT). Nothing is sent when the range already matches. min_price must be > 0 and max_price > min_price (omitted max_price keeps the current maximum when it is above the minimum). The answer carries before and after, and the change is logged. Read mercadolivre_get_pricing_automation first. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + $itemId + [
                    'min_price' => ['type' => 'number', 'exclusiveMinimum' => 0],
                    'max_price' => ['type' => 'number', 'exclusiveMinimum' => 0],
                    'rule_id' => ['type' => 'string', 'enum' => ['INT', 'INT_EXT'], 'description' => 'Optional; defaults to the current rule or the best one offered.'],
                ], 'required' => ['company_id', 'item_id', 'min_price'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_optin_catalog_listing',
                'description' => 'Opts a traditional Mercado Livre listing into the catalog (POST /items/catalog_listings with item_id, catalog_product_id and, for listings with variations, variation_id: one call per variation). It only sends when the eligibility read right before says READY_FOR_OPTIN, reads again after, answers with before and after (and the new catalog item id) and logs the change. catalog_product_id must be the catalog product whose datasheet matches what is being sold: the seller confirms it. It changes no price. Read mercadolivre_get_catalog_eligibility first. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + $itemId + [
                    'catalog_product_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Catalog product id, e.g. MLB12345678.'],
                    'variation_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Required when the listing has variations.'],
                ], 'required' => ['company_id', 'item_id', 'catalog_product_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_add_item_to_promotion',
                'description' => 'Joins a Mercado Livre listing to a promotion by price (POST /seller-promotions/items/{item}). DEAL and SELLER_CAMPAIGN need promotion_id and the listing must be a candidate there; PRICE_DISCOUNT (individual discount) needs start_date and finish_date (local AAAA-MM-DDTHH:MM:SS, today or later, up to 14 days). deal_price must be below the reference price, a 5% to 80% discount and inside the credible range Mercado Livre reports; top_deal_price (optional) is for top buyers and below deal_price. Reads before, refuses invalid requests without sending, reads after, answers with before/after and logs the change. The listing base price is not changed. Read mercadolivre_get_item_promotions first. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + $itemId + [
                    'promotion_type' => ['type' => 'string', 'enum' => ['DEAL', 'SELLER_CAMPAIGN', 'PRICE_DISCOUNT']],
                    'promotion_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9][A-Za-z0-9_-]{2,63}$', 'description' => 'Required for DEAL and SELLER_CAMPAIGN.'],
                    'deal_price' => ['type' => 'number', 'exclusiveMinimum' => 0],
                    'top_deal_price' => ['type' => 'number', 'exclusiveMinimum' => 0],
                    'start_date' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}$', 'description' => 'PRICE_DISCOUNT only.'],
                    'finish_date' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}$', 'description' => 'PRICE_DISCOUNT only.'],
                ], 'required' => ['company_id', 'item_id', 'promotion_type', 'deal_price'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_remove_item_from_promotion',
                'description' => 'Removes a Mercado Livre listing from one promotion (DELETE /seller-promotions/items/{item}?promotion_type=&promotion_id=; PRICE_DISCOUNT needs no promotion_id). Only sends when the listing is in that promotion, reads after, answers with before/after and logs the change. Never bulk deletes. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + $itemId + [
                    'promotion_type' => ['type' => 'string', 'enum' => ['DEAL', 'SELLER_CAMPAIGN', 'PRICE_DISCOUNT']],
                    'promotion_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9][A-Za-z0-9_-]{2,63}$', 'description' => 'Required for DEAL and SELLER_CAMPAIGN.'],
                ], 'required' => ['company_id', 'item_id', 'promotion_type'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_create_seller_campaign',
                'description' => 'Creates a manual seller campaign (POST /seller-promotions/promotions, SELLER_CAMPAIGN / FLEXIBLE_PERCENTAGE). Exception: campaigns normally come from Mercado Livre invitations. Dates are local AAAA-MM-DDTHH:MM:SS, start today or later, up to 14 days; a campaign with the same name is refused. Answers with the created campaign and logs the change. Add items afterwards with mercadolivre_add_item_to_promotion. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + [
                    'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                    'start_date' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}$'],
                    'finish_date' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}$'],
                ], 'required' => ['company_id', 'name', 'start_date', 'finish_date'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_update_ads_campaign',
                'description' => 'Pauses/activates a Product Ads campaign and/or changes its daily budget (PUT /marketplace/advertising/{site}/product_ads/campaigns/{id}). Reads the campaign before, sends only the fields that really change (nothing when it already has those values), refuses a budget outside 1-100000 or more than 5x the current one in a single change, reads after, answers with before/after and logs the change. Read with mercadolivre_get_ads_campaign first. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + [
                    'campaign_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$'],
                    'advertiser_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,20}$'],
                    'status' => ['type' => 'string', 'enum' => ['active', 'paused']],
                    'budget' => ['type' => 'number', 'minimum' => 1, 'maximum' => 100000, 'description' => 'Average daily budget of the campaign.'],
                ], 'required' => ['company_id', 'campaign_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_sync_full_replenishment',
                'description' => 'Runs now the Full replenishment sync into the ERP: reads the Mercado Livre planning (read-only there) and stores the suggested quantity and the stock the channel reports on the ERP Full warehouse (the routine does the same daily). Never changes sellable stock or anything at Mercado Livre. Answers before/after (rows and changed products) and logs both. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['country' => ['type' => 'string', 'pattern' => '^[A-Z]{2}$', 'default' => 'BR']], 'required' => ['company_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_answer_question',
                'description' => 'Answers a pre-sale question (POST /answers, up to 2000 characters). Only an UNANSWERED question accepts it. Reads the question before, sends, reads after and answers before/after (also logged without tokens). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['question_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$'], 'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MERCADOLIVRE_ANSWER_MAX_LENGTH]], 'required' => ['company_id', 'question_id', 'text'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_block_question_buyer',
                'description' => 'Blocks a buyer from asking questions on the seller listings (POST /users/{seller_id}/questions_blacklist). Refuses blocking oneself or an already blocked buyer. Reads the blocklist before and after and answers before/after (also logged). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['buyer_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Buyer user id (from mercadolivre_list_questions).']], 'required' => ['company_id', 'buyer_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_unblock_question_buyer',
                'description' => 'Removes a buyer from the questions blocklist (DELETE /users/{seller_id}/questions_blacklist/{buyer_id}); refuses a buyer that is not blocked. Answers before/after (also logged). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['buyer_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$']], 'required' => ['company_id', 'buyer_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_send_pack_message',
                'description' => 'Answers the buyer of a pack in the post-sale chat (POST /messages/packs/{pack_id}/sellers/{seller_id}?tag=post_sale, up to 350 characters, no line breaks). The seller never starts a conversation: it needs a buyer message first, and a blocked conversation is refused. Reads the conversation before and after and answers before/after (also logged). Read mercadolivre_get_pack_messages first. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['pack_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$'], 'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MERCADOLIVRE_MESSAGE_MAX_LENGTH]], 'required' => ['company_id', 'pack_id', 'text'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_send_claim_message',
                'description' => 'Sends a message in a claim to the buyer (receiver_role=complainant, needs the send_message_to_complainant action, claim stage) or to the Mercado Livre mediator (receiver_role=mediator, send_message_to_mediator, dispute stage); 1 to 2000 characters, no attachments. Reads the claim and the messages before and after and answers before/after (also logged without tokens). Read mercadolivre_get_claim first. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['claim_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from mercadolivre_list_claims).'], 'receiver_role' => ['type' => 'string', 'enum' => ['complainant', 'mediator']], 'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MERCADOLIVRE_CLAIM_MESSAGE_MAX_LENGTH]], 'required' => ['company_id', 'claim_id', 'receiver_role', 'text'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_open_claim_dispute',
                'description' => 'Asks Mercado Livre to mediate a claim (POST /post-purchase/v1/claims/{id}/actions/open-dispute); needs the open_dispute action. After it, messages go to the mediator. Answers before/after (also logged). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['claim_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from mercadolivre_list_claims).']], 'required' => ['company_id', 'claim_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_refund_claim',
                'description' => 'Refunds the buyer in full (POST .../expected-resolutions/refund) and closes the claim in the buyer favour; needs the refund action. Cannot be undone: needs confirm=true. Answers before/after (also logged). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['claim_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from mercadolivre_list_claims).'], 'confirm' => ['type' => 'boolean', 'const' => true, 'description' => 'Must be true: the action cannot be undone.']], 'required' => ['company_id', 'claim_id', 'confirm'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_partial_refund_claim',
                'description' => 'Offers the buyer a partial refund (POST .../expected-resolutions/partial-refund); needs the allow_partial_refund action and a percentage among the offers of mercadolivre_get_claim_resolutions (never 100, never below the minimum restriction). If the buyer accepts, the claim closes. Needs confirm=true. Answers before/after (also logged). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['claim_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from mercadolivre_list_claims).'], 'percentage' => ['type' => 'number', 'exclusiveMinimum' => 0, 'exclusiveMaximum' => 100], 'confirm' => ['type' => 'boolean', 'const' => true, 'description' => 'Must be true: the action cannot be undone.']], 'required' => ['company_id', 'claim_id', 'percentage', 'confirm'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_allow_claim_return',
                'description' => 'Accepts the return of the product (POST .../expected-resolutions/allow-return): the buyer gets a return label and the refund follows the return shipping; needs the allow_return action. Answers before/after (also logged). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['claim_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from mercadolivre_list_claims).']], 'required' => ['company_id', 'claim_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_add_claim_shipping_evidence',
                'description' => 'Sends proof that the seller shipped (type=shipping_evidence; shipping_method mail needs shipping_company_name + date_shipped; entrusted needs also destination_agency + receiver_name; personal_delivery; email needs receiver_email + date_shipped) or a shipping promise (type=handling_shipping_evidence + handling_date). Needs the add_shipping_evidence action, is refused during mediation and cannot be edited after it is sent: needs confirm=true. Attachments are names of files already uploaded to Mercado Livre. Receiver data is sent to Mercado Livre but never returned or logged. Answers before/after. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['claim_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from mercadolivre_list_claims).'], 'type' => ['type' => 'string', 'enum' => ['shipping_evidence', 'handling_shipping_evidence'], 'default' => 'shipping_evidence'], 'shipping_method' => ['type' => 'string', 'enum' => self::MERCADOLIVRE_CLAIM_SHIPPING_METHODS], 'shipping_company_name' => ['type' => 'string', 'maxLength' => 200], 'destination_agency' => ['type' => 'string', 'maxLength' => 200], 'date_shipped' => ['type' => 'string', 'description' => 'yyyy-MM-dd or yyyy-MM-dd\'T\'HH:mm:ss.SSS-0300'], 'date_delivered' => ['type' => 'string'], 'handling_date' => ['type' => 'string', 'description' => 'Shipping promise date (type=handling_shipping_evidence).'], 'tracking_number' => ['type' => 'string', 'maxLength' => 200], 'receiver_name' => ['type' => 'string', 'maxLength' => 200], 'receiver_id' => ['type' => 'string', 'maxLength' => 200], 'receiver_email' => ['type' => 'string', 'maxLength' => 200], 'attachments' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_.-]{1,125}$']], 'confirm' => ['type' => 'boolean', 'const' => true, 'description' => 'Must be true: the action cannot be undone.']], 'required' => ['company_id', 'claim_id', 'confirm'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_review_claim_return',
                'description' => 'Reviews a return that arrived (POST /post-purchase/v1/returns/{return_id}/return-review). Without reason = OK (needs return_review_ok). With reason (from mercadolivre_list_return_reasons) + message = failed review (needs return_review_fail; SRF2 and SRF4 need attachments already uploaded to Mercado Livre; file upload is not offered here). Needs confirm=true. Answers before/after (also logged). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['claim_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from mercadolivre_list_claims).'], 'reason' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{1,3}$', 'description' => 'Omit for an OK review (product arrived as expected). Otherwise a reason id of mercadolivre_list_return_reasons.'], 'message' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MERCADOLIVRE_CLAIM_MESSAGE_MAX_LENGTH], 'attachments' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_.-]{1,125}$']], 'order_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Only for cart returns with several orders.'], 'confirm' => ['type' => 'boolean', 'const' => true, 'description' => 'Must be true: the action cannot be undone.']], 'required' => ['company_id', 'claim_id', 'confirm'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_add_pack_note',
                'description' => 'Adds a private note (up to 300 characters) to a pack, visible to the seller team, not to the buyer (POST /packs/{id}/notes). Reads the notes before and after and answers before/after (also logged without the text). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['pack_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Pack id (the order pack_id; for an order without pack, the order id).'], 'note' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MERCADOLIVRE_PACK_NOTE_MAX_LENGTH]], 'required' => ['company_id', 'pack_id', 'note'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_get_shipment_label',
                'description' => 'Downloads the label of one shipment of the seller (GET /shipment_labels, response_type pdf or zpl2) as content_base64 (up to 3 MB). Mercado Livre marks the shipment as printed when it is downloaded, so this is a write: it reads the shipment before and after and answers before/after (also logged without the file). Only for shipments ready to ship. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['shipment_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Shipment id (the order shipping_id).'], 'response_type' => ['type' => 'string', 'enum' => self::MERCADOLIVRE_LABEL_TYPES, 'default' => 'pdf']], 'required' => ['company_id', 'shipment_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_send_order_feedback',
                'description' => 'Gives the seller feedback of a sale (POST /orders/{id}/feedback): fulfilled true/false, rating positive/neutral/negative, optional message (up to 160 characters); a not fulfilled sale needs a reason (e.g. OUT_OF_STOCK) and may restock the item. Mercado Livre accepts it only once, so it needs confirm=true and is refused when it already exists. Reads the feedback before and after and answers before/after (also logged). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['order_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Mercado Livre order id (from mercadolivre_search_orders).'], 'fulfilled' => ['type' => 'boolean'], 'rating' => ['type' => 'string', 'enum' => self::MERCADOLIVRE_FEEDBACK_RATINGS], 'message' => ['type' => 'string', 'maxLength' => self::MERCADOLIVRE_FEEDBACK_MAX_LENGTH], 'reason' => ['type' => 'string', 'pattern' => '^[A-Z_]{3,60}$', 'description' => 'Required when fulfilled is false, e.g. OUT_OF_STOCK.'], 'restock_item' => ['type' => 'boolean'], 'confirm' => ['type' => 'boolean', 'const' => true, 'description' => 'Must be true: the feedback cannot be changed afterwards.']], 'required' => ['company_id', 'order_id', 'fulfilled', 'rating', 'confirm'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_reply_order_feedback',
                'description' => 'Replies publicly (up to 160 characters) to the feedback the buyer left on an order (POST /feedback/{id}/reply); needs a buyer feedback without reply. Reads the feedback before and after and answers before/after (also logged). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['order_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Mercado Livre order id (from mercadolivre_search_orders).'], 'reply' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MERCADOLIVRE_FEEDBACK_MAX_LENGTH]], 'required' => ['company_id', 'order_id', 'reply'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_add_listing_picture',
                'description' => 'Adds a picture to a listing from a public URL (source) or an already uploaded picture id (picture_id), only one of them (POST /items/{id}/pictures). Respects the category picture limit and refuses closed listings. Reads the listing before and after and answers before/after (also logged without the URL). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.'], 'source' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 1000, 'description' => 'Public http(s) URL of the image (a new image needs a new file name).'], 'picture_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{5,80}$', 'description' => 'Picture id (from mercadolivre_get_listing_pictures).']], 'required' => ['company_id', 'item_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_remove_listing_picture',
                'description' => 'Removes one picture of a listing (PUT /items/{id} with the remaining pictures). Never removes the last picture nor a picture used by a variation (change the variation pictures first). Reads before and after and answers before/after (also logged). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.'], 'picture_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{5,80}$', 'description' => 'Picture id (from mercadolivre_get_listing_pictures).']], 'required' => ['company_id', 'item_id', 'picture_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_reorder_listing_pictures',
                'description' => 'Reorders the pictures of a listing; the first one is the cover. picture_ids must be exactly the current pictures (no more, no less). Reads before and after and answers before/after (also logged). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.'], 'picture_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 30, 'items' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{5,80}$'], 'description' => 'All current picture ids in the new order.']], 'required' => ['company_id', 'item_id', 'picture_ids'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_add_listing_variation',
                'description' => 'Adds a variation to a listing that already has variations (POST /items/{id}/variations): attribute_combinations with the same attributes as the others and a value that does not repeat, price, available_quantity, picture_ids and optional seller_custom_field (SKU). Refused for a listing without variations or closed. Reads before and after and answers before/after (also logged). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.'], 'attribute_combinations' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 6, 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'pattern' => '^[A-Z0-9_]{2,60}$'], 'value_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,20}$'], 'value_name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], 'required' => ['id'], 'additionalProperties' => false], 'description' => 'Same attributes as the other variations, with a value that does not repeat.'], 'price' => ['type' => 'number', 'exclusiveMinimum' => 0], 'available_quantity' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 999999], 'picture_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 30, 'items' => ['type' => 'string', 'minLength' => 5, 'maxLength' => 1000], 'description' => 'Picture ids of the listing (or public URLs of new pictures).'], 'seller_custom_field' => ['type' => 'string', 'maxLength' => 100]], 'required' => ['company_id', 'item_id', 'attribute_combinations', 'price', 'available_quantity', 'picture_ids'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_update_listing_variation',
                'description' => 'Changes price, available_quantity, picture_ids and/or seller_custom_field of ONE variation; the other variations are kept (every variation id is always sent, Mercado Livre deletes the ones left out). A price change above 50% needs confirm=true. Reads before and after and answers before/after (also logged). For the whole listing price prefer the price automation tools. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.'], 'variation_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Variation id (from mercadolivre_get_listing_variations).'], 'price' => ['type' => 'number', 'exclusiveMinimum' => 0], 'available_quantity' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 999999], 'picture_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 30, 'items' => ['type' => 'string', 'minLength' => 5, 'maxLength' => 1000], 'description' => 'Picture ids of the listing (or public URLs of new pictures).'], 'seller_custom_field' => ['type' => 'string', 'maxLength' => 100], 'confirm' => ['type' => 'boolean', 'default' => false, 'description' => 'Must be true to confirm the sensitive case described.']], 'required' => ['company_id', 'item_id', 'variation_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_remove_listing_variation',
                'description' => 'Removes one variation (DELETE /items/{id}/variations/{vid}). Never removes the last variation (use mercadolivre_update_item_status to close). A variation with stock or sales needs confirm=true. Reads before and after and answers before/after (also logged). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.'], 'variation_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Variation id (from mercadolivre_get_listing_variations).'], 'confirm' => ['type' => 'boolean', 'default' => false, 'description' => 'Must be true to confirm the sensitive case described.']], 'required' => ['company_id', 'item_id', 'variation_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_set_listing_attributes',
                'description' => 'Sets attributes of a listing (PUT /items/{id} with only the attributes sent): 1 to 30 of {id, value_id or value_name}. Clearing an attribute (value null) needs confirm=true. Answers before/after of those attributes (also logged). Read mercadolivre_get_listing_attributes first. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.'], 'attributes' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 30, 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'pattern' => '^[A-Z0-9_]{2,60}$'], 'value_id' => ['type' => ['string', 'null'], 'pattern' => '^[0-9-]{1,20}$'], 'value_name' => ['type' => ['string', 'null'], 'maxLength' => 255]], 'required' => ['id'], 'additionalProperties' => false]], 'confirm' => ['type' => 'boolean', 'default' => false, 'description' => 'Must be true to confirm the sensitive case described.']], 'required' => ['company_id', 'item_id', 'attributes'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_change_listing_type',
                'description' => 'Changes the listing type (POST /items/{id}/listing_type), only to a type Mercado Livre allows now (see mercadolivre_get_listing_types). It changes fees and exposure, so confirm=true is required. Reads before and after and answers before/after (also logged). Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.'], 'listing_type_id' => ['type' => 'string', 'pattern' => '^[a-z_]{3,30}$', 'description' => 'e.g. gold_special, gold_pro.'], 'confirm' => ['type' => 'boolean', 'const' => true, 'description' => 'Must be true: fees and exposure change.']], 'required' => ['company_id', 'item_id', 'listing_type_id', 'confirm'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_retry_notification',
                'description' => 'Puts a FAILED notification event (status error, after the automatic retries) back in the integration queue to be processed again; the worker reprocesses it idempotently. Answers before/after. Events that are not in error are refused. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['event_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,18}$', 'description' => 'Event id (from mercadolivre_list_notifications).']], 'required' => ['company_id', 'event_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_reprocess_missed_feeds',
                'description' => 'Reads GET /missed_feeds (notifications Mercado Livre could not deliver, kept 2 days) and passes the ones of this seller through the same queue as the webhook, without duplicating what was already received (queued/duplicates counts in the answer; run again if has_more). Optional topic. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + ['topic' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{3,40}$', 'description' => 'Notification topic, e.g. orders_v2, questions, post_purchase, items_prices (see mercadolivre_get_notification_topics).']], 'required' => ['company_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_sync_item',
                'description' => 'Pushes stock (and price, when the integration supports it) of the local product linked to this listing to Mercado Livre, reusing the existing integration sync. Fails with a clear message when the listing is not linked to a local product. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + $itemId, 'required' => ['company_id', 'item_id'], 'additionalProperties' => false]];
            $definitions[] = ['name' => 'mercadolivre_upload_item_clip',
                'description' => 'Uploads a clip (short vertical video) to an ACTIVE Mercado Livre listing (POST /marketplace/items/{id}/clips/upload). Requirements: MP4/MOV/MPEG/AVI, vertical, 10-61 seconds, minimum 360x640, with audio. Send the file as video_base64 (max ' . (self::MERCADOLIVRE_CLIP_MAX_BYTES / 1048576) . ' MB decoded over MCP; compress larger files first). The clip enters Mercado Livre moderation for 24-48h: verify later with mercadolivre_get_item_clips. If Mercado Livre answers 403 (PolicyAgent), the Clips API is not enabled for this app/listing and the video must be uploaded in the seller panel instead. Requires the mcp:write scope.',
                'inputSchema' => ['type' => 'object', 'properties' => $company + $itemId + [
                    'filename' => ['type' => 'string', 'minLength' => 5, 'maxLength' => 255, 'description' => 'File name with extension .mp4, .mov, .mpeg or .avi.'],
                    'video_base64' => ['type' => 'string', 'minLength' => 1, 'maxLength' => (int) (ceil(self::MERCADOLIVRE_CLIP_MAX_BYTES / 3) * 4), 'description' => 'Base64 of the raw video file (no data: prefix).'],
                    'site_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$', 'description' => 'Site of the listing, e.g. MLB. Defaults to the item id prefix.'],
                ], 'required' => ['company_id', 'item_id', 'filename', 'video_base64'], 'additionalProperties' => false]];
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
            'mercadolivre_get_order_finance' => $this->mercadoLivreResource($arguments, 'order_id', fn (int $id, string $key): array => $this->mercadoLivre()->getOrderFinance($id, $key)),
            'mercadolivre_get_item_clips' => $this->mercadoLivreResource($arguments, 'item_id', fn (int $id, string $key): array => $this->mercadoLivre()->getItemClips($id, $this->mercadoLivreId($key, 'item_id'))),
            'mercadolivre_upload_item_clip' => $this->mercadoLivreUploadItemClip($arguments),
            'mercadolivre_get_price_to_win' => $this->mercadoLivreGetPriceToWin($arguments),
            'mercadolivre_list_losing_items' => $this->mercadoLivreListLosingItems($arguments),
            'mercadolivre_get_catalog_eligibility' => $this->mercadoLivreGetCatalogEligibility($arguments),
            'mercadolivre_list_promotions' => $this->mercadoLivre()->listPromotions($this->mercadoLivreCompanyId($arguments)),
            'mercadolivre_get_promotion' => $this->mercadoLivreGetPromotion($arguments),
            'mercadolivre_get_item_promotions' => $this->mercadoLivre()->getItemPromotions($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments)),
            'mercadolivre_add_item_to_promotion' => $this->mercadoLivreAddItemToPromotion($arguments),
            'mercadolivre_remove_item_from_promotion' => $this->mercadoLivreRemoveItemFromPromotion($arguments),
            'mercadolivre_create_seller_campaign' => $this->mercadoLivreCreateSellerCampaign($arguments),
            'mercadolivre_list_ads_advertisers' => $this->mercadoLivre()->listAdsAdvertisers($this->mercadoLivreCompanyId($arguments)),
            'mercadolivre_list_ads_campaigns' => $this->mercadoLivreListAdsCampaigns($arguments),
            'mercadolivre_get_ads_campaign' => $this->mercadoLivreGetAdsCampaign($arguments),
            'mercadolivre_list_ads_campaign_ads' => $this->mercadoLivreListAdsCampaignAds($arguments),
            'mercadolivre_update_ads_campaign' => $this->mercadoLivreUpdateAdsCampaign($arguments),
            'mercadolivre_get_full_stock' => $this->mercadoLivreGetFullStock($arguments),
            'mercadolivre_list_full_operations' => $this->mercadoLivreListFullOperations($arguments),
            'mercadolivre_get_full_operation' => $this->mercadoLivre()->getFullOperation($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreFullOperationId($arguments)),
            'mercadolivre_get_full_replenishment' => $this->mercadoLivreGetFullReplenishment($arguments),
            'mercadolivre_get_full_report' => $this->mercadoLivreGetFullReport($arguments),
            'mercadolivre_get_full_stock_age' => $this->mercadoLivreGetFullStockAge($arguments),
            'mercadolivre_sync_full_replenishment' => $this->mercadoLivre()->syncFullReplenishment($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreFullCountry($arguments)),
            'mercadolivre_list_questions' => $this->mercadoLivreListQuestions($arguments),
            'mercadolivre_get_question' => $this->mercadoLivre()->getQuestion($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'question_id')),
            'mercadolivre_answer_question' => $this->mercadoLivre()->answerQuestion($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'question_id'), $this->mercadoLivreText($arguments, self::MERCADOLIVRE_ANSWER_MAX_LENGTH)),
            'mercadolivre_list_question_blocklist' => $this->mercadoLivreListQuestionBlocklist($arguments),
            'mercadolivre_block_question_buyer' => $this->mercadoLivre()->blockQuestionBuyer($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'buyer_id')),
            'mercadolivre_unblock_question_buyer' => $this->mercadoLivre()->unblockQuestionBuyer($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'buyer_id')),
            'mercadolivre_list_unread_messages' => $this->mercadoLivre()->listUnreadMessages($this->mercadoLivreCompanyId($arguments)),
            'mercadolivre_get_pack_messages' => $this->mercadoLivreGetPackMessages($arguments),
            'mercadolivre_send_pack_message' => $this->mercadoLivre()->sendPackMessage($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'pack_id'), $this->mercadoLivreText($arguments, self::MERCADOLIVRE_MESSAGE_MAX_LENGTH)),
            'mercadolivre_list_claims' => $this->mercadoLivreListClaims($arguments),
            'mercadolivre_get_claim' => $this->mercadoLivre()->getClaim($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'claim_id')),
            'mercadolivre_get_claim_messages' => $this->mercadoLivre()->getClaimMessages($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'claim_id')),
            'mercadolivre_get_claim_evidences' => $this->mercadoLivre()->getClaimEvidences($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'claim_id')),
            'mercadolivre_get_claim_history' => $this->mercadoLivre()->getClaimHistory($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'claim_id')),
            'mercadolivre_get_claim_resolutions' => $this->mercadoLivre()->getClaimResolutions($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'claim_id')),
            'mercadolivre_get_claim_return' => $this->mercadoLivre()->getClaimReturn($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'claim_id')),
            'mercadolivre_list_return_reasons' => $this->mercadoLivre()->listReturnReasons($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'claim_id')),
            'mercadolivre_send_claim_message' => $this->mercadoLivreSendClaimMessage($arguments),
            'mercadolivre_open_claim_dispute' => $this->mercadoLivre()->openClaimDispute($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'claim_id')),
            'mercadolivre_refund_claim' => $this->mercadoLivre()->refundClaim($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'claim_id'), $this->mercadoLivreConfirm($arguments)),
            'mercadolivre_partial_refund_claim' => $this->mercadoLivrePartialRefundClaim($arguments),
            'mercadolivre_allow_claim_return' => $this->mercadoLivre()->allowClaimReturn($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'claim_id')),
            'mercadolivre_add_claim_shipping_evidence' => $this->mercadoLivreAddClaimShippingEvidence($arguments),
            'mercadolivre_review_claim_return' => $this->mercadoLivreReviewClaimReturn($arguments),
            'mercadolivre_get_order_payments' => $this->mercadoLivre()->getOrderPayments($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'order_id')),
            'mercadolivre_get_order_discounts' => $this->mercadoLivre()->getOrderDiscounts($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'order_id')),
            'mercadolivre_get_order_shipments' => $this->mercadoLivre()->getOrderShipments($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'order_id')),
            'mercadolivre_get_order_feedback' => $this->mercadoLivre()->getOrderFeedback($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'order_id')),
            'mercadolivre_get_pack' => $this->mercadoLivre()->getPack($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'pack_id')),
            'mercadolivre_list_pack_notes' => $this->mercadoLivre()->listPackNotes($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'pack_id')),
            'mercadolivre_add_pack_note' => $this->mercadoLivreAddPackNote($arguments),
            'mercadolivre_get_shipment' => $this->mercadoLivre()->getShipment($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'shipment_id')),
            'mercadolivre_get_shipment_label' => $this->mercadoLivreGetShipmentLabel($arguments),
            'mercadolivre_list_pending_shipments' => $this->mercadoLivreListPendingShipments($arguments),
            'mercadolivre_send_order_feedback' => $this->mercadoLivreSendOrderFeedback($arguments),
            'mercadolivre_reply_order_feedback' => $this->mercadoLivreReplyOrderFeedback($arguments),
            'mercadolivre_list_billing_periods' => $this->mercadoLivreListBillingPeriods($arguments),
            'mercadolivre_get_billing_payments' => $this->mercadoLivreGetBillingPayments($arguments),
            'mercadolivre_get_billing_payment_charges' => $this->mercadoLivreGetBillingPaymentCharges($arguments),
            'mercadolivre_get_listings_batch' => $this->mercadoLivreGetListingsBatch($arguments),
            'mercadolivre_get_listing_variations' => $this->mercadoLivre()->getListingVariations($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments)),
            'mercadolivre_get_listing_pictures' => $this->mercadoLivre()->getListingPictures($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments)),
            'mercadolivre_get_listing_attributes' => $this->mercadoLivre()->getListingAttributes($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments)),
            'mercadolivre_get_listing_quality' => $this->mercadoLivre()->getListingQuality($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments)),
            'mercadolivre_get_listing_infractions' => $this->mercadoLivreGetListingInfractions($arguments),
            'mercadolivre_get_listing_moderation' => $this->mercadoLivre()->getListingModeration($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments)),
            'mercadolivre_get_listing_types' => $this->mercadoLivre()->getListingTypes($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments)),
            'mercadolivre_get_listing_visits' => $this->mercadoLivreGetListingVisits($arguments),
            'mercadolivre_add_listing_picture' => $this->mercadoLivreAddListingPicture($arguments),
            'mercadolivre_remove_listing_picture' => $this->mercadoLivre()->removeListingPicture($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments), $this->mercadoLivrePictureId($arguments['picture_id'] ?? null)),
            'mercadolivre_reorder_listing_pictures' => $this->mercadoLivreReorderListingPictures($arguments),
            'mercadolivre_add_listing_variation' => $this->mercadoLivreAddListingVariation($arguments),
            'mercadolivre_update_listing_variation' => $this->mercadoLivreUpdateListingVariation($arguments),
            'mercadolivre_remove_listing_variation' => $this->mercadoLivre()->removeListingVariation($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments), $this->mercadoLivreNumericId($arguments, 'variation_id'), $this->mercadoLivreOptionalConfirm($arguments)),
            'mercadolivre_set_listing_attributes' => $this->mercadoLivreSetListingAttributes($arguments),
            'mercadolivre_change_listing_type' => $this->mercadoLivreChangeListingType($arguments),
            'mercadolivre_get_notification_topics' => $this->mercadoLivre()->getNotificationTopics($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreBoundedInt($arguments, 'days', 7, 1, 30)),
            'mercadolivre_list_notifications' => $this->mercadoLivreListNotifications($arguments),
            'mercadolivre_get_notification' => $this->mercadoLivre()->getNotification($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'event_id')),
            'mercadolivre_get_missed_feeds' => $this->mercadoLivre()->getMissedFeeds($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreOptionalTopic($arguments), $this->mercadoLivreBoundedInt($arguments, 'limit', 50, 1, 50), $this->mercadoLivreBoundedInt($arguments, 'offset', 0, 0, 100000)),
            'mercadolivre_retry_notification' => $this->mercadoLivre()->retryNotification($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'event_id')),
            'mercadolivre_reprocess_missed_feeds' => $this->mercadoLivre()->reprocessMissedFeeds($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreOptionalTopic($arguments)),
            'mercadolivre_optin_catalog_listing' => $this->mercadoLivreOptInCatalogListing($arguments),
            'mercadolivre_get_pricing_automation' => $this->mercadoLivreResource($arguments, 'item_id', fn (int $id, string $key): array => $this->mercadoLivre()->getPricingAutomation($id, $this->mercadoLivreId($key, 'item_id'))),
            'mercadolivre_set_pricing_automation' => $this->mercadoLivreSetPricingAutomation($arguments),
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

    private function mercadoLivreImportOrders(array $arguments): array
    {
        $limit = isset($arguments['limit']) && is_int($arguments['limit']) ? $arguments['limit'] : 20;
        $status = isset($arguments['status']) && is_string($arguments['status']) ? $arguments['status'] : null;

        return $this->mercadoLivre()->importOrders($this->mercadoLivreCompanyId($arguments), $limit, $status);
    }

    private function mercadoLivreImportProducts(array $arguments): array
    {
        $showcaseId = $arguments['showcase_id'] ?? null;
        $limit = $arguments['limit'] ?? 50;
        if (!is_int($showcaseId) || $showcaseId < 1 || !is_int($limit) || $limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('showcase_id and limit are invalid');
        }
        return $this->mercadoLivre()->importProducts($this->mercadoLivreCompanyId($arguments), $showcaseId, $limit);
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

    private function mercadoLivreCreateItem(array $arguments): array
    {
        $item = $arguments['item'] ?? null;
        if (!is_array($item) || $item === [] || array_is_list($item)) {
            throw new \InvalidArgumentException('item must be the Mercado Livre item object');
        }
        foreach (['category_id', 'price', 'currency_id', 'available_quantity', 'listing_type_id'] as $required) {
            if (!array_key_exists($required, $item) || $item[$required] === '' || $item[$required] === null) {
                throw new \InvalidArgumentException('item.' . $required . ' is required');
            }
        }
        // User-product categories (e.g. MLB3843) require family_name and
        // reject title; other categories require title. Accept either one
        // and drop title whenever family_name is present (#237).
        $familyName = $item['family_name'] ?? null;
        if ($familyName !== null && (!is_string($familyName) || trim($familyName) === '')) {
            throw new \InvalidArgumentException('item.family_name must be a non-empty string');
        }
        if (is_string($familyName) && trim($familyName) !== '') {
            $item['family_name'] = trim($familyName);
            unset($item['title']);
        } elseif (!isset($item['title']) || !is_string($item['title']) || trim($item['title']) === '') {
            throw new \InvalidArgumentException('item.title is required (or item.family_name for user-product categories)');
        }
        if (array_key_exists('description', $item)) {
            throw new \InvalidArgumentException('Send the description with mercadolivre_update_item_description after creating the item');
        }
        $validateOnly = $arguments['validate_only'] ?? false;
        $pauseAfterCreate = $arguments['pause_after_create'] ?? true;
        if (!is_bool($validateOnly) || !is_bool($pauseAfterCreate)) {
            throw new \InvalidArgumentException('validate_only and pause_after_create must be booleans');
        }

        return $this->mercadoLivre()->createItem($this->mercadoLivreCompanyId($arguments), $item, $validateOnly, $pauseAfterCreate);
    }

    private function mercadoLivreUpdateItem(array $arguments): array
    {
        $fields = $arguments['fields'] ?? null;
        if (!is_array($fields) || $fields === [] || array_is_list($fields)) {
            throw new \InvalidArgumentException('fields must be an object with at least one field');
        }
        if (array_key_exists('status', $fields)) {
            throw new \InvalidArgumentException('Use mercadolivre_update_item_status to change status');
        }
        if (array_key_exists('description', $fields)) {
            throw new \InvalidArgumentException('Use mercadolivre_update_item_description to change the description');
        }
        $unknown = array_diff(array_keys($fields), self::MERCADOLIVRE_UPDATABLE_FIELDS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unsupported fields: ' . implode(', ', $unknown));
        }
        if (array_key_exists('price', $fields) && (!is_int($fields['price']) && !is_float($fields['price']) || $fields['price'] <= 0)) {
            throw new \InvalidArgumentException('price must be a positive number');
        }
        if (array_key_exists('available_quantity', $fields) && (!is_int($fields['available_quantity']) || $fields['available_quantity'] < 0)) {
            throw new \InvalidArgumentException('available_quantity must be a non-negative integer');
        }

        return $this->mercadoLivre()->updateItem($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments), $fields);
    }

    private function mercadoLivreUpdateItemDescription(array $arguments): array
    {
        $text = $arguments['plain_text'] ?? null;
        if (!is_string($text) || trim($text) === '' || mb_strlen($text) > 50000) {
            throw new \InvalidArgumentException('plain_text is required (max 50000 characters)');
        }

        return $this->mercadoLivre()->updateItemDescription($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments), $text);
    }

    private function mercadoLivreUpdateItemStatus(array $arguments): array
    {
        $status = $arguments['status'] ?? null;
        if (!in_array($status, ['active', 'paused', 'closed'], true)) {
            throw new \InvalidArgumentException('status must be active, paused or closed');
        }
        if ($status === 'closed' && ($arguments['confirm_close'] ?? false) !== true) {
            throw new \InvalidArgumentException('Closing a listing is permanent on Mercado Livre: send confirm_close=true to proceed');
        }

        return $this->mercadoLivre()->updateItemStatus($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments), $status);
    }

    private function mercadoLivreGetPriceToWin(array $arguments): array
    {
        $offers = $arguments['include_offers'] ?? false;
        if (!is_bool($offers)) {
            throw new \InvalidArgumentException('include_offers must be a boolean');
        }

        return $this->mercadoLivre()->getPriceToWin($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments), $offers);
    }

    private function mercadoLivreListLosingItems(array $arguments): array
    {
        $status = $arguments['status'] ?? 'losing';
        if (!is_string($status) || !in_array($status, ['losing', 'sharing_first_place', 'winning', 'no_data', 'all'], true)) {
            throw new \InvalidArgumentException('status must be losing, sharing_first_place, winning, no_data or all');
        }
        $refresh = $arguments['refresh'] ?? false;
        $limit = $arguments['limit'] ?? 100;
        if (!is_bool($refresh) || !is_int($limit) || $limit < 1 || $limit > 500) {
            throw new \InvalidArgumentException('refresh must be a boolean and limit an integer between 1 and 500');
        }

        return $this->mercadoLivre()->listCompetition($this->mercadoLivreCompanyId($arguments), $status, $refresh, $limit);
    }

    private function mercadoLivreGetCatalogEligibility(array $arguments): array
    {
        $ids = $arguments['item_ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > 20) {
            throw new \InvalidArgumentException('item_ids must be a list of 1 to 20 item ids');
        }
        $clean = [];
        foreach ($ids as $id) {
            if (!is_string($id)) {
                throw new \InvalidArgumentException('item_ids must contain only item ids');
            }
            $clean[] = $this->mercadoLivreId(trim($id), 'item_ids');
        }

        return $this->mercadoLivre()->getCatalogEligibility($this->mercadoLivreCompanyId($arguments), array_values(array_unique($clean)));
    }

    private function mercadoLivreOptInCatalogListing(array $arguments): array
    {
        $product = $arguments['catalog_product_id'] ?? null;
        if (!is_string($product)) {
            throw new \InvalidArgumentException('catalog_product_id is required');
        }
        $variation = $arguments['variation_id'] ?? null;
        if ($variation !== null && (!is_int($variation) || $variation < 1)) {
            throw new \InvalidArgumentException('variation_id must be an integer greater than zero');
        }

        return $this->mercadoLivre()->optInCatalogListing(
            $this->mercadoLivreCompanyId($arguments),
            $this->mercadoLivreItemId($arguments),
            $this->mercadoLivreId(trim($product), 'catalog_product_id'),
            $variation
        );
    }

    private function mercadoLivrePromotionId(mixed $value, bool $required): ?string
    {
        if ($value === null && !$required) {
            return null;
        }
        if (!is_string($value) || preg_match(self::MERCADOLIVRE_PROMOTION_ID_PATTERN, trim($value)) !== 1) {
            throw new \InvalidArgumentException('promotion_id must look like P-MLB1806015');
        }

        return trim($value);
    }

    private function mercadoLivreGetPromotion(array $arguments): array
    {
        $type = $arguments['promotion_type'] ?? null;
        if (!is_string($type) || !in_array($type, self::MERCADOLIVRE_PROMOTION_TYPES, true)) {
            throw new \InvalidArgumentException('promotion_type is invalid');
        }
        $include = $arguments['include_items'] ?? true;
        $status = $arguments['status'] ?? null;
        $limit = $arguments['limit'] ?? 50;
        $after = $arguments['search_after'] ?? null;
        if (!is_bool($include) || ($status !== null && (!is_string($status) || preg_match('/^[a-z_]{3,30}$/', $status) !== 1))
            || !is_int($limit) || $limit < 1 || $limit > 50 || ($after !== null && (!is_string($after) || strlen($after) > 600))) {
            throw new \InvalidArgumentException('include_items/status/limit/search_after are invalid');
        }
        $itemId = $arguments['item_id'] ?? null;
        if ($itemId !== null) {
            $itemId = $this->mercadoLivreId(is_string($itemId) ? trim($itemId) : '', 'item_id');
        }

        return $this->mercadoLivre()->getPromotion($this->mercadoLivreCompanyId($arguments), $this->mercadoLivrePromotionId($arguments['promotion_id'] ?? null, true), $type, $include, $status, $itemId, $limit, $after);
    }

    private function mercadoLivreAddItemToPromotion(array $arguments): array
    {
        $type = $arguments['promotion_type'] ?? null;
        if (!is_string($type) || !in_array($type, ['DEAL', 'SELLER_CAMPAIGN', 'PRICE_DISCOUNT'], true)) {
            throw new \InvalidArgumentException('promotion_type must be DEAL, SELLER_CAMPAIGN or PRICE_DISCOUNT');
        }
        $price = $arguments['deal_price'] ?? null;
        $top = $arguments['top_deal_price'] ?? null;
        if (!(is_int($price) || is_float($price)) || $price <= 0) {
            throw new \InvalidArgumentException('deal_price must be a number greater than zero');
        }
        if ($top !== null && (!(is_int($top) || is_float($top)) || $top <= 0 || $top >= $price)) {
            throw new \InvalidArgumentException('top_deal_price must be greater than zero and below deal_price');
        }
        $input = ['promotion_type' => $type, 'deal_price' => $price];
        if ($type === 'PRICE_DISCOUNT') {
            foreach (['start_date', 'finish_date'] as $field) {
                $value = $arguments[$field] ?? null;
                if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $value) !== 1) {
                    throw new \InvalidArgumentException($field . ' must look like 2026-12-23T00:00:00');
                }
                $input[$field] = $value;
            }
        } else {
            $input['promotion_id'] = $this->mercadoLivrePromotionId($arguments['promotion_id'] ?? null, true);
        }
        if ($top !== null) {
            $input['top_deal_price'] = $top;
        }

        return $this->mercadoLivre()->joinPromotion($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments), $input);
    }

    private function mercadoLivreRemoveItemFromPromotion(array $arguments): array
    {
        $type = $arguments['promotion_type'] ?? null;
        if (!is_string($type) || !in_array($type, ['DEAL', 'SELLER_CAMPAIGN', 'PRICE_DISCOUNT'], true)) {
            throw new \InvalidArgumentException('promotion_type must be DEAL, SELLER_CAMPAIGN or PRICE_DISCOUNT');
        }

        return $this->mercadoLivre()->leavePromotion(
            $this->mercadoLivreCompanyId($arguments),
            $this->mercadoLivreItemId($arguments),
            $type,
            $this->mercadoLivrePromotionId($arguments['promotion_id'] ?? null, $type !== 'PRICE_DISCOUNT')
        );
    }

    private function mercadoLivreCreateSellerCampaign(array $arguments): array
    {
        $name = $arguments['name'] ?? null;
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 100) {
            throw new \InvalidArgumentException('name is required (up to 100 characters)');
        }
        $dates = [];
        foreach (['start_date', 'finish_date'] as $field) {
            $value = $arguments[$field] ?? null;
            if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $value) !== 1) {
                throw new \InvalidArgumentException($field . ' must look like 2026-12-23T00:00:00');
            }
            $dates[] = $value;
        }

        return $this->mercadoLivre()->createSellerCampaign($this->mercadoLivreCompanyId($arguments), trim($name), $dates[0], $dates[1]);
    }

    private function mercadoLivreAdsCampaignId(array $arguments): string
    {
        $id = $arguments['campaign_id'] ?? null;
        if (!is_string($id) || preg_match('/^[1-9][0-9]{0,19}$/', trim($id)) !== 1) {
            throw new \InvalidArgumentException('campaign_id must be the numeric Product Ads campaign id');
        }

        return trim($id);
    }

    private function mercadoLivreAdsAdvertiserId(array $arguments): ?string
    {
        $id = $arguments['advertiser_id'] ?? null;
        if ($id === null) {
            return null;
        }
        if (!is_string($id) || preg_match('/^[0-9]{1,20}$/', trim($id)) !== 1) {
            throw new \InvalidArgumentException('advertiser_id must be numeric');
        }

        return trim($id);
    }

    /** @return array{0: ?string, 1: ?string, 2: ?array} date_from, date_to, metrics */
    private function mercadoLivreAdsWindow(array $arguments): array
    {
        $dates = [];
        foreach (['date_from', 'date_to'] as $field) {
            $value = $arguments[$field] ?? null;
            if ($value !== null && (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1)) {
                throw new \InvalidArgumentException($field . ' must look like 2026-12-01');
            }
            $dates[] = $value;
        }
        $metrics = $arguments['metrics'] ?? null;
        if ($metrics !== null) {
            if (!is_array($metrics) || !array_is_list($metrics) || count($metrics) > 30) {
                throw new \InvalidArgumentException('metrics must be a list of metric names');
            }
            foreach ($metrics as $metric) {
                if (!is_string($metric) || !in_array($metric, self::MERCADOLIVRE_ADS_METRICS, true)) {
                    throw new \InvalidArgumentException('metrics contains an unknown metric');
                }
            }
        }

        return [$dates[0], $dates[1], $metrics];
    }

    private function mercadoLivreAdsPaging(array $arguments, int $maxLimit): array
    {
        $limit = $arguments['limit'] ?? 50;
        $offset = $arguments['offset'] ?? 0;
        if (!is_int($limit) || $limit < 1 || $limit > $maxLimit || !is_int($offset) || $offset < 0 || $offset > 9999) {
            throw new \InvalidArgumentException('limit/offset are invalid');
        }

        return [$limit, $offset];
    }

    private function mercadoLivreListAdsCampaigns(array $arguments): array
    {
        [$from, $to, $metrics] = $this->mercadoLivreAdsWindow($arguments);
        [$limit, $offset] = $this->mercadoLivreAdsPaging($arguments, 50);
        $status = $arguments['status'] ?? null;
        $summary = $arguments['summary'] ?? false;
        if (($status !== null && !in_array($status, ['active', 'paused', 'deleted'], true)) || !is_bool($summary)) {
            throw new \InvalidArgumentException('status/summary are invalid');
        }

        return $this->mercadoLivre()->listAdsCampaigns($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreAdsAdvertiserId($arguments), $status, $from, $to, $metrics, $limit, $offset, $summary);
    }

    private function mercadoLivreGetAdsCampaign(array $arguments): array
    {
        [$from, $to, $metrics] = $this->mercadoLivreAdsWindow($arguments);

        return $this->mercadoLivre()->getAdsCampaign($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreAdsCampaignId($arguments), $this->mercadoLivreAdsAdvertiserId($arguments), $from, $to, $metrics);
    }

    private function mercadoLivreListAdsCampaignAds(array $arguments): array
    {
        [$from, $to, $metrics] = $this->mercadoLivreAdsWindow($arguments);
        [$limit, $offset] = $this->mercadoLivreAdsPaging($arguments, 200);
        $status = $arguments['status'] ?? null;
        if ($status !== null && (!is_string($status) || preg_match('/^[a-z_]{3,20}$/', $status) !== 1)) {
            throw new \InvalidArgumentException('status is invalid');
        }

        return $this->mercadoLivre()->listAdsCampaignAds($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreAdsCampaignId($arguments), $this->mercadoLivreAdsAdvertiserId($arguments), $from, $to, $metrics, $status, $limit, $offset);
    }

    private function mercadoLivreUpdateAdsCampaign(array $arguments): array
    {
        $status = $arguments['status'] ?? null;
        $budget = $arguments['budget'] ?? null;
        if ($status === null && $budget === null) {
            throw new \InvalidArgumentException('status (active|paused) and/or budget is required');
        }
        if ($status !== null && !in_array($status, ['active', 'paused'], true)) {
            throw new \InvalidArgumentException('status must be active or paused');
        }
        if ($budget !== null && (!(is_int($budget) || is_float($budget)) || $budget < 1 || $budget > 100000)) {
            throw new \InvalidArgumentException('budget must be a number between 1 and 100000 (daily budget)');
        }

        return $this->mercadoLivre()->updateAdsCampaign($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreAdsCampaignId($arguments), $status, $budget === null ? null : (float) $budget, $this->mercadoLivreAdsAdvertiserId($arguments));
    }

    private function mercadoLivreFullInventoryId(mixed $id): string
    {
        if (!is_string($id) || preg_match('/^[A-Za-z0-9]{4,20}$/', trim($id)) !== 1) {
            throw new \InvalidArgumentException('inventory_id must be the Full inventory_id (4 to 20 letters/digits)');
        }

        return trim($id);
    }

    private function mercadoLivreFullOperationId(array $arguments): string
    {
        $id = $arguments['operation_id'] ?? null;
        if (!is_string($id) || preg_match('/^[1-9][0-9]{0,19}$/', trim($id)) !== 1) {
            throw new \InvalidArgumentException('operation_id must be the numeric Full operation id');
        }

        return trim($id);
    }

    private function mercadoLivreFullCountry(array $arguments): string
    {
        $country = $arguments['country'] ?? 'BR';
        if (!is_string($country) || preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new \InvalidArgumentException('country must be two upper-case letters (e.g. BR)');
        }

        return $country;
    }

    /** @param list<string> $allowed */
    private function mercadoLivreFullEnumList(array $arguments, string $field, array $allowed, int $max): ?string
    {
        $value = $arguments[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !array_is_list($value) || count($value) > $max) {
            throw new \InvalidArgumentException($field . ' must be a list of up to ' . $max . ' values');
        }
        foreach ($value as $v) {
            if (!is_string($v) || !in_array($v, $allowed, true)) {
                throw new \InvalidArgumentException($field . ' contains an invalid value');
            }
        }

        return $value === [] ? null : implode(',', $value);
    }

    /** @return array{0: int, 1: int} */
    private function mercadoLivreFullPaging(array $arguments): array
    {
        $limit = $arguments['limit'] ?? 20;
        $offset = $arguments['offset'] ?? 0;
        if (!is_int($limit) || $limit < 1 || $limit > 20 || !is_int($offset) || $offset < 0 || $offset > 9999) {
            throw new \InvalidArgumentException('limit (1-20)/offset (0-9999) are invalid');
        }

        return [$limit, $offset];
    }

    private function mercadoLivreGetFullStock(array $arguments): array
    {
        $itemId = $arguments['item_id'] ?? null;
        if ($itemId !== null && (!is_string($itemId) || preg_match('/^ML[A-Z][0-9]{5,15}$/', trim($itemId)) !== 1)) {
            throw new \InvalidArgumentException('item_id must look like MLB1557246024');
        }
        $ids = $arguments['inventory_ids'] ?? null;
        if ($ids !== null) {
            if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > 10) {
                throw new \InvalidArgumentException('inventory_ids must be a list of 1 to 10 inventory_id');
            }
            $ids = implode(',', array_map($this->mercadoLivreFullInventoryId(...), $ids));
        }
        if ($itemId === null && $ids === null) {
            throw new \InvalidArgumentException('item_id or inventory_ids is required');
        }
        $conditions = $arguments['conditions'] ?? true;
        if (!is_bool($conditions)) {
            throw new \InvalidArgumentException('conditions must be a boolean');
        }

        return $this->mercadoLivre()->getFullStock($this->mercadoLivreCompanyId($arguments), $itemId === null ? null : trim($itemId), $ids, $conditions);
    }

    private function mercadoLivreListFullOperations(array $arguments): array
    {
        $dates = [];
        foreach (['date_from', 'date_to'] as $field) {
            $value = $arguments[$field] ?? null;
            if ($value !== null && (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1)) {
                throw new \InvalidArgumentException($field . ' must look like 2026-12-01');
            }
            $dates[] = $value;
        }
        $type = $arguments['type'] ?? null;
        if ($type !== null && (!is_string($type) || preg_match('/^[A-Za-z_]{3,40}$/', $type) !== 1)) {
            throw new \InvalidArgumentException('type is invalid (e.g. inbound_reception)');
        }
        $scroll = $arguments['scroll'] ?? null;
        if ($scroll !== null && (!is_string($scroll) || preg_match('/^[A-Za-z0-9+\/=:_-]{1,600}$/', $scroll) !== 1)) {
            throw new \InvalidArgumentException('scroll is invalid');
        }
        $limit = $arguments['limit'] ?? 100;
        if (!is_int($limit) || $limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException('limit must be between 1 and 1000');
        }

        return $this->mercadoLivre()->listFullOperations($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreFullInventoryId($arguments['inventory_id'] ?? null), $dates[0], $dates[1], $type, $limit, $scroll);
    }

    private function mercadoLivreGetFullReplenishment(array $arguments): array
    {
        $product = $arguments['user_product_id'] ?? null;
        if ($product !== null && (!is_string($product) || preg_match('/^(U|MLAU|MLBU|MLMU|MCOU|MLCU)[0-9]{1,10}$/', $product) !== 1)) {
            throw new \InvalidArgumentException('user_product_id must look like MLBU763575079');
        }
        [$limit, $offset] = $this->mercadoLivreFullPaging($arguments);

        return $this->mercadoLivre()->getFullReplenishment(
            $this->mercadoLivreCompanyId($arguments),
            $product,
            $this->mercadoLivreFullCountry($arguments),
            $this->mercadoLivreFullEnumList($arguments, 'shipping_urgency', self::MERCADOLIVRE_FULL_URGENCIES, 5),
            $this->mercadoLivreFullEnumList($arguments, 'product_tags', ['STAR_PRODUCTS'], 1),
            $limit,
            $offset
        );
    }

    private function mercadoLivreGetFullReport(array $arguments): array
    {
        [$limit, $offset] = $this->mercadoLivreFullPaging($arguments);

        return $this->mercadoLivre()->getFullReport(
            $this->mercadoLivreCompanyId($arguments),
            $this->mercadoLivreFullCountry($arguments),
            $this->mercadoLivreFullEnumList($arguments, 'shipping_urgency', self::MERCADOLIVRE_FULL_URGENCIES, 5),
            $this->mercadoLivreFullEnumList($arguments, 'product_tags', ['STAR_PRODUCTS'], 1),
            $limit,
            $offset
        );
    }

    private function mercadoLivreGetFullStockAge(array $arguments): array
    {
        $rates = $arguments['rates'] ?? null;
        if ($rates !== null) {
            if (!is_array($rates) || array_is_list($rates) && $rates !== []) {
                throw new \InvalidArgumentException('rates must be an object band => R$ per unit');
            }
            foreach ($rates as $band => $rate) {
                if (!in_array((string) $band, self::MERCADOLIVRE_FULL_BANDS, true) || !(is_int($rate) || is_float($rate)) || $rate < 0 || $rate > 1000) {
                    throw new \InvalidArgumentException('rates: valid bands are ' . implode(', ', self::MERCADOLIVRE_FULL_BANDS) . ' with a value from 0 to 1000');
                }
            }
        }

        return $this->mercadoLivre()->getFullStockAge($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreFullInventoryId($arguments['inventory_id'] ?? null), $rates);
    }

    private function mercadoLivreNumericId(array $arguments, string $field): string
    {
        $id = $arguments[$field] ?? null;
        if (!is_string($id) || preg_match('/^[1-9][0-9]{0,19}$/', trim($id)) !== 1) {
            throw new \InvalidArgumentException($field . ' must be a numeric id');
        }

        return trim($id);
    }

    private function mercadoLivreText(array $arguments, int $max): string
    {
        $text = $arguments['text'] ?? null;
        if (!is_string($text) || trim($text) === '' || mb_strlen(trim($text)) > $max) {
            throw new \InvalidArgumentException('text must have 1 to ' . $max . ' characters');
        }

        return trim($text);
    }

    /** @return array{0: int, 1: int} */
    private function mercadoLivrePaging(array $arguments, int $maxLimit, int $maxOffset): array
    {
        $limit = $arguments['limit'] ?? 50;
        $offset = $arguments['offset'] ?? 0;
        if (!is_int($limit) || $limit < 1 || $limit > $maxLimit || !is_int($offset) || $offset < 0 || $offset > $maxOffset) {
            throw new \InvalidArgumentException('limit (1-' . $maxLimit . ')/offset (0-' . $maxOffset . ') are invalid');
        }

        return [$limit, $offset];
    }

    private function mercadoLivreListQuestions(array $arguments): array
    {
        $status = $arguments['status'] ?? null;
        if ($status !== null && (!is_string($status) || !in_array($status, self::MERCADOLIVRE_QUESTION_STATUSES, true))) {
            throw new \InvalidArgumentException('status must be one of ' . implode(', ', self::MERCADOLIVRE_QUESTION_STATUSES));
        }
        $itemId = $arguments['item_id'] ?? null;
        if ($itemId !== null && (!is_string($itemId) || preg_match(self::MERCADOLIVRE_ID_PATTERN, trim($itemId)) !== 1)) {
            throw new \InvalidArgumentException('item_id must look like MLB1234567890');
        }
        $from = $arguments['from_user_id'] ?? null;
        if ($from !== null) {
            $from = $this->mercadoLivreNumericId(['from_user_id' => $from], 'from_user_id');
        }
        $sort = $arguments['sort'] ?? 'DESC';
        if (!is_string($sort) || !in_array($sort, ['ASC', 'DESC'], true)) {
            throw new \InvalidArgumentException('sort must be ASC or DESC');
        }
        [$limit, $offset] = $this->mercadoLivrePaging($arguments, 50, 9999);

        return $this->mercadoLivre()->listQuestions($this->mercadoLivreCompanyId($arguments), $status, $itemId === null ? null : trim($itemId), $from, $limit, $offset, $sort);
    }

    private function mercadoLivreListQuestionBlocklist(array $arguments): array
    {
        [$limit, $offset] = $this->mercadoLivrePaging($arguments, 1000, 99999);

        return $this->mercadoLivre()->listQuestionBlocklist($this->mercadoLivreCompanyId($arguments), $limit, $offset);
    }

    private function mercadoLivreGetPackMessages(array $arguments): array
    {
        [$limit, $offset] = $this->mercadoLivrePaging($arguments, 100, 9999);

        return $this->mercadoLivre()->getPackMessages($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'pack_id'), $limit, $offset);
    }

    private function mercadoLivrePictureId(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[A-Za-z0-9_-]{5,80}$/', trim($value)) !== 1) {
            throw new \InvalidArgumentException('picture_id is invalid');
        }

        return trim($value);
    }

    private function mercadoLivreOptionalConfirm(array $arguments): bool
    {
        $confirm = $arguments['confirm'] ?? false;
        if (!is_bool($confirm)) {
            throw new \InvalidArgumentException('confirm must be a boolean');
        }

        return $confirm;
    }

    private function mercadoLivreOptionalDate(array $arguments, string $field): ?string
    {
        $value = $arguments[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw new \InvalidArgumentException($field . ' must be YYYY-MM-DD');
        }

        return $value;
    }

    private function mercadoLivreBoundedInt(array $arguments, string $field, int $default, int $min, int $max): int
    {
        $value = $arguments[$field] ?? $default;
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException($field . ' must be ' . $min . ' to ' . $max);
        }

        return $value;
    }

    private function mercadoLivreOptionalTopic(array $arguments): ?string
    {
        $topic = $arguments['topic'] ?? null;
        if ($topic === null) {
            return null;
        }
        if (!is_string($topic) || preg_match('/^[A-Za-z0-9_-]{3,40}$/', trim($topic)) !== 1) {
            throw new \InvalidArgumentException('topic is invalid');
        }

        return trim($topic);
    }

    private function mercadoLivreListNotifications(array $arguments): array
    {
        $status = $arguments['status'] ?? null;
        if ($status !== null && (!is_string($status) || !in_array($status, ['queued', 'processing', 'processed', 'error', 'pending'], true))) {
            throw new \InvalidArgumentException('status must be queued, processing, processed, error or pending');
        }
        $attention = $arguments['attention_only'] ?? false;
        if (!is_bool($attention)) {
            throw new \InvalidArgumentException('attention_only must be a boolean');
        }

        return $this->mercadoLivre()->listNotifications(
            $this->mercadoLivreCompanyId($arguments),
            $this->mercadoLivreOptionalTopic($arguments),
            $status,
            $attention,
            $this->mercadoLivreOptionalDate($arguments, 'since'),
            $this->mercadoLivreBoundedInt($arguments, 'limit', 30, 1, 100),
            $this->mercadoLivreBoundedInt($arguments, 'offset', 0, 0, 100000)
        );
    }

    private function mercadoLivreGetListingsBatch(array $arguments): array
    {
        $ids = $arguments['item_ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > 20) {
            throw new \InvalidArgumentException('item_ids must have 1 to 20 item ids');
        }
        $ids = array_map(fn (mixed $id): string => $this->mercadoLivreId(is_string($id) ? trim($id) : '', 'item_ids'), $ids);
        $include = $arguments['include'] ?? [];
        if (!is_array($include) || !array_is_list($include) || array_diff($include, ['quality', 'visits']) !== []) {
            throw new \InvalidArgumentException('include accepts quality and visits');
        }

        return $this->mercadoLivre()->getListingsBatch($this->mercadoLivreCompanyId($arguments), $ids, array_values(array_unique($include)));
    }

    private function mercadoLivreGetListingInfractions(array $arguments): array
    {
        $itemId = isset($arguments['item_id']) ? $this->mercadoLivreItemId($arguments) : null;
        $limit = $arguments['limit'] ?? 20;
        $offset = $arguments['offset'] ?? 0;
        if (!is_int($limit) || $limit < 1 || $limit > 20 || !is_int($offset) || $offset < 0 || $offset > 10000) {
            throw new \InvalidArgumentException('limit must be 1 to 20 and offset 0 to 10000');
        }

        return $this->mercadoLivre()->getListingInfractions($this->mercadoLivreCompanyId($arguments), $itemId, $this->mercadoLivreOptionalDate($arguments, 'since'), $this->mercadoLivreOptionalDate($arguments, 'until'), $limit, $offset);
    }

    private function mercadoLivreGetListingVisits(array $arguments): array
    {
        $last = $arguments['last'] ?? 30;
        if (!is_int($last) || $last < 1 || $last > 150) {
            throw new \InvalidArgumentException('last must be 1 to 150');
        }

        return $this->mercadoLivre()->getListingVisits($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments), $last, $this->mercadoLivreOptionalDate($arguments, 'ending'));
    }

    private function mercadoLivreAddListingPicture(array $arguments): array
    {
        $source = $arguments['source'] ?? null;
        $pictureId = $arguments['picture_id'] ?? null;
        if (($source === null) === ($pictureId === null)) {
            throw new \InvalidArgumentException('send source or picture_id, only one of them');
        }
        if ($source !== null && (!is_string($source) || trim($source) === '' || strlen($source) > 1000)) {
            throw new \InvalidArgumentException('source must be a public image URL');
        }
        $pictureId = $pictureId === null ? null : $this->mercadoLivrePictureId($pictureId);

        return $this->mercadoLivre()->addListingPicture($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments), $source === null ? null : trim($source), $pictureId);
    }

    private function mercadoLivreReorderListingPictures(array $arguments): array
    {
        $ids = $arguments['picture_ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > 30) {
            throw new \InvalidArgumentException('picture_ids must have 1 to 30 picture ids');
        }

        return $this->mercadoLivre()->reorderListingPictures($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments), array_map(fn (mixed $id): string => $this->mercadoLivrePictureId($id), $ids));
    }

    /** @return array<string, mixed> */
    private function mercadoLivreVariationFields(array $arguments, array $names): array
    {
        $fields = [];
        foreach ($names as $name) {
            if (!array_key_exists($name, $arguments)) {
                continue;
            }
            $value = $arguments[$name];
            $ok = match ($name) {
                'price' => (is_int($value) || is_float($value)) && $value > 0,
                'available_quantity' => is_int($value) && $value >= 0 && $value <= 999999,
                'picture_ids' => is_array($value) && array_is_list($value) && $value !== [] && count($value) <= 30 && array_filter($value, static fn (mixed $v): bool => !is_string($v) || trim($v) === '' || strlen($v) > 1000) === [],
                'seller_custom_field' => is_string($value) && mb_strlen(trim($value)) <= 100,
                'attribute_combinations' => is_array($value) && array_is_list($value) && $value !== [] && count($value) <= 6,
                default => false,
            };
            if (!$ok) {
                throw new \InvalidArgumentException($name . ' is invalid');
            }
            $fields[$name] = $value;
        }

        return $fields;
    }

    private function mercadoLivreAddListingVariation(array $arguments): array
    {
        $fields = $this->mercadoLivreVariationFields($arguments, ['attribute_combinations', 'price', 'available_quantity', 'picture_ids', 'seller_custom_field']);
        foreach (['attribute_combinations', 'price', 'available_quantity', 'picture_ids'] as $required) {
            if (!isset($fields[$required])) {
                throw new \InvalidArgumentException($required . ' is required');
            }
        }

        return $this->mercadoLivre()->addListingVariation($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments), $fields);
    }

    private function mercadoLivreUpdateListingVariation(array $arguments): array
    {
        $fields = $this->mercadoLivreVariationFields($arguments, ['price', 'available_quantity', 'picture_ids', 'seller_custom_field']);
        if ($fields === []) {
            throw new \InvalidArgumentException('send price, available_quantity, picture_ids or seller_custom_field');
        }

        return $this->mercadoLivre()->updateListingVariation($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments), $this->mercadoLivreNumericId($arguments, 'variation_id'), $fields, $this->mercadoLivreOptionalConfirm($arguments));
    }

    private function mercadoLivreSetListingAttributes(array $arguments): array
    {
        $attributes = $arguments['attributes'] ?? null;
        if (!is_array($attributes) || !array_is_list($attributes) || $attributes === [] || count($attributes) > 30) {
            throw new \InvalidArgumentException('attributes must have 1 to 30 items');
        }
        foreach ($attributes as $attribute) {
            if (!is_array($attribute) || !is_string($attribute['id'] ?? null) || preg_match('/^[A-Z0-9_]{2,60}$/', $attribute['id']) !== 1) {
                throw new \InvalidArgumentException('each attribute needs an id in capital letters');
            }
        }

        return $this->mercadoLivre()->setListingAttributes($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments), $attributes, $this->mercadoLivreOptionalConfirm($arguments));
    }

    private function mercadoLivreChangeListingType(array $arguments): array
    {
        $type = $arguments['listing_type_id'] ?? null;
        if (!is_string($type) || preg_match('/^[a-z_]{3,30}$/', trim($type)) !== 1) {
            throw new \InvalidArgumentException('listing_type_id is invalid');
        }
        $confirm = $this->mercadoLivreConfirm($arguments);

        return $this->mercadoLivre()->changeListingType($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreItemId($arguments), trim($type), $confirm);
    }

    private function mercadoLivreConfirm(array $arguments): bool
    {
        if (($arguments['confirm'] ?? null) !== true) {
            throw new \InvalidArgumentException('confirm must be true: the action cannot be undone');
        }

        return true;
    }

    /** @return list<string> */
    private function mercadoLivreAttachmentNames(array $arguments): array
    {
        $names = $arguments['attachments'] ?? [];
        if (!is_array($names) || count($names) > 10) {
            throw new \InvalidArgumentException('attachments must list up to 10 file names');
        }
        foreach ($names as $name) {
            if (!is_string($name) || preg_match('/^[A-Za-z0-9_.-]{1,125}$/', $name) !== 1) {
                throw new \InvalidArgumentException('attachments must list file names (letters, numbers, dot, hyphen, underscore)');
            }
        }

        return array_values($names);
    }

    private function mercadoLivreListClaims(array $arguments): array
    {
        $filters = [];
        foreach (['status' => self::MERCADOLIVRE_CLAIM_STATUSES, 'type' => self::MERCADOLIVRE_CLAIM_TYPES, 'stage' => self::MERCADOLIVRE_CLAIM_STAGES] as $field => $allowed) {
            $value = $arguments[$field] ?? null;
            if ($value !== null && (!is_string($value) || !in_array($value, $allowed, true))) {
                throw new \InvalidArgumentException($field . ' must be one of ' . implode(', ', $allowed));
            }
            $filters[$field] = $value;
        }
        foreach (['order_id', 'pack_id'] as $field) {
            $filters[$field] = isset($arguments[$field]) ? $this->mercadoLivreNumericId($arguments, $field) : null;
        }
        if ($filters['order_id'] !== null && $filters['pack_id'] !== null) {
            throw new \InvalidArgumentException('order_id and pack_id cannot be used together');
        }
        [$limit, $offset] = $this->mercadoLivrePaging($arguments + ['limit' => 30], 100, 9899);

        return $this->mercadoLivre()->listClaims($this->mercadoLivreCompanyId($arguments), $filters['status'], $filters['type'], $filters['stage'], $filters['order_id'], $filters['pack_id'], $limit, $offset);
    }

    private function mercadoLivreSendClaimMessage(array $arguments): array
    {
        $role = $arguments['receiver_role'] ?? null;
        if (!is_string($role) || !in_array($role, ['complainant', 'mediator'], true)) {
            throw new \InvalidArgumentException('receiver_role must be complainant or mediator');
        }

        return $this->mercadoLivre()->sendClaimMessage($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'claim_id'), $role, $this->mercadoLivreText($arguments, self::MERCADOLIVRE_CLAIM_MESSAGE_MAX_LENGTH));
    }

    private function mercadoLivrePartialRefundClaim(array $arguments): array
    {
        $percentage = $arguments['percentage'] ?? null;
        if ((!is_int($percentage) && !is_float($percentage)) || $percentage <= 0 || $percentage >= 100) {
            throw new \InvalidArgumentException('percentage must be greater than 0 and less than 100');
        }

        return $this->mercadoLivre()->partialRefundClaim($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'claim_id'), (float) $percentage, $this->mercadoLivreConfirm($arguments));
    }

    private function mercadoLivreAddClaimShippingEvidence(array $arguments): array
    {
        $type = $arguments['type'] ?? 'shipping_evidence';
        if (!is_string($type) || !in_array($type, ['shipping_evidence', 'handling_shipping_evidence'], true)) {
            throw new \InvalidArgumentException('type must be shipping_evidence or handling_shipping_evidence');
        }
        $evidence = ['type' => $type, 'attachments' => $this->mercadoLivreAttachmentNames($arguments)];
        if ($type === 'shipping_evidence') {
            $method = $arguments['shipping_method'] ?? null;
            if (!is_string($method) || !in_array($method, self::MERCADOLIVRE_CLAIM_SHIPPING_METHODS, true)) {
                throw new \InvalidArgumentException('shipping_method must be one of ' . implode(', ', self::MERCADOLIVRE_CLAIM_SHIPPING_METHODS));
            }
            $evidence['shipping_method'] = $method;
        }
        foreach (['shipping_company_name', 'destination_agency', 'date_shipped', 'date_delivered', 'handling_date', 'tracking_number', 'receiver_name', 'receiver_id', 'receiver_email'] as $field) {
            if (isset($arguments[$field])) {
                if (!is_string($arguments[$field]) || mb_strlen($arguments[$field]) > 200) {
                    throw new \InvalidArgumentException($field . ' must be a string up to 200 characters');
                }
                $evidence[$field] = trim($arguments[$field]);
            }
        }

        return $this->mercadoLivre()->addClaimShippingEvidence($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'claim_id'), $evidence, $this->mercadoLivreConfirm($arguments));
    }

    private function mercadoLivreReviewClaimReturn(array $arguments): array
    {
        $review = [];
        if (isset($arguments['reason'])) {
            if (!is_string($arguments['reason']) || preg_match('/^[A-Z]{3}[0-9]{1,3}$/', $arguments['reason']) !== 1) {
                throw new \InvalidArgumentException('reason must look like SRF2');
            }
            $review = ['reason' => $arguments['reason'], 'message' => $this->mercadoLivreText($arguments + ['text' => $arguments['message'] ?? null], self::MERCADOLIVRE_CLAIM_MESSAGE_MAX_LENGTH), 'attachments' => $this->mercadoLivreAttachmentNames($arguments)];
            if (isset($arguments['order_id'])) {
                $review['order_id'] = $this->mercadoLivreNumericId($arguments, 'order_id');
            }
        }

        return $this->mercadoLivre()->reviewClaimReturn($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'claim_id'), $review, $this->mercadoLivreConfirm($arguments));
    }

    private function mercadoLivreAddPackNote(array $arguments): array
    {
        $note = $arguments['note'] ?? null;
        if (!is_string($note) || trim($note) === '' || mb_strlen(trim($note)) > self::MERCADOLIVRE_PACK_NOTE_MAX_LENGTH) {
            throw new \InvalidArgumentException('note must have 1 to ' . self::MERCADOLIVRE_PACK_NOTE_MAX_LENGTH . ' characters');
        }

        return $this->mercadoLivre()->addPackNote($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'pack_id'), trim($note));
    }

    private function mercadoLivreGetShipmentLabel(array $arguments): array
    {
        $type = $arguments['response_type'] ?? 'pdf';
        if (!is_string($type) || !in_array($type, self::MERCADOLIVRE_LABEL_TYPES, true)) {
            throw new \InvalidArgumentException('response_type must be pdf or zpl2');
        }

        return $this->mercadoLivre()->getShipmentLabel($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'shipment_id'), $type);
    }

    private function mercadoLivreListPendingShipments(array $arguments): array
    {
        $refresh = $arguments['refresh'] ?? false;
        if (!is_bool($refresh)) {
            throw new \InvalidArgumentException('refresh must be a boolean');
        }

        return $this->mercadoLivre()->listPendingShipments($this->mercadoLivreCompanyId($arguments), $refresh);
    }

    private function mercadoLivreSendOrderFeedback(array $arguments): array
    {
        $confirm = $this->mercadoLivreConfirm($arguments);
        $fulfilled = $arguments['fulfilled'] ?? null;
        if (!is_bool($fulfilled)) {
            throw new \InvalidArgumentException('fulfilled must be a boolean');
        }
        $rating = $arguments['rating'] ?? null;
        if (!is_string($rating) || !in_array($rating, self::MERCADOLIVRE_FEEDBACK_RATINGS, true)) {
            throw new \InvalidArgumentException('rating must be positive, neutral or negative');
        }
        $message = $arguments['message'] ?? null;
        if ($message !== null && (!is_string($message) || mb_strlen(trim($message)) > self::MERCADOLIVRE_FEEDBACK_MAX_LENGTH)) {
            throw new \InvalidArgumentException('message must have up to ' . self::MERCADOLIVRE_FEEDBACK_MAX_LENGTH . ' characters');
        }
        $reason = $arguments['reason'] ?? null;
        if ($reason !== null && (!is_string($reason) || preg_match('/^[A-Z_]{3,60}$/', $reason) !== 1)) {
            throw new \InvalidArgumentException('reason is invalid');
        }
        if (!$fulfilled && $reason === null) {
            throw new \InvalidArgumentException('reason is required when fulfilled is false');
        }
        $restock = $arguments['restock_item'] ?? null;
        if ($restock !== null && !is_bool($restock)) {
            throw new \InvalidArgumentException('restock_item must be a boolean');
        }

        return $this->mercadoLivre()->sendOrderFeedback($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'order_id'), $fulfilled, $rating, $message === null ? null : trim($message), $reason, $restock, $confirm);
    }

    private function mercadoLivreReplyOrderFeedback(array $arguments): array
    {
        $reply = $arguments['reply'] ?? null;
        if (!is_string($reply) || trim($reply) === '' || mb_strlen(trim($reply)) > self::MERCADOLIVRE_FEEDBACK_MAX_LENGTH) {
            throw new \InvalidArgumentException('reply must have 1 to ' . self::MERCADOLIVRE_FEEDBACK_MAX_LENGTH . ' characters');
        }

        return $this->mercadoLivre()->replyOrderFeedback($this->mercadoLivreCompanyId($arguments), $this->mercadoLivreNumericId($arguments, 'order_id'), trim($reply));
    }

    private function mercadoLivreListBillingPeriods(array $arguments): array
    {
        [$limit, $offset] = $this->mercadoLivrePaging($arguments + ['limit' => 12], 24, 1000);

        return $this->mercadoLivre()->listBillingPeriods($this->mercadoLivreCompanyId($arguments), $limit, $offset);
    }

    private function mercadoLivreGetBillingPayments(array $arguments): array
    {
        $key = $arguments['period_key'] ?? null;
        if (!is_string($key) || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', trim($key)) !== 1) {
            throw new \InvalidArgumentException('period_key must be a date (AAAA-MM-DD) from mercadolivre_list_billing_periods');
        }
        [$limit, $offset] = $this->mercadoLivrePaging($arguments, 200, 10000);

        return $this->mercadoLivre()->getBillingPayments($this->mercadoLivreCompanyId($arguments), trim($key), $limit, $offset);
    }

    private function mercadoLivreGetBillingPaymentCharges(array $arguments): array
    {
        $id = $arguments['payment_id'] ?? null;
        if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,40}$/', trim($id)) !== 1) {
            throw new \InvalidArgumentException('payment_id is invalid');
        }
        [$limit, $offset] = $this->mercadoLivrePaging($arguments + ['limit' => 100], 500, 10000);

        return $this->mercadoLivre()->getBillingPaymentCharges($this->mercadoLivreCompanyId($arguments), trim($id), $limit, $offset);
    }

    private function mercadoLivreSetPricingAutomation(array $arguments): array
    {
        $min = $arguments['min_price'] ?? null;
        $max = $arguments['max_price'] ?? null;
        if (!is_int($min) && !is_float($min) || $min <= 0) {
            throw new \InvalidArgumentException('min_price must be a number greater than zero');
        }
        if ($max !== null && (!(is_int($max) || is_float($max)) || $max <= $min)) {
            throw new \InvalidArgumentException('max_price must be a number greater than min_price');
        }
        $rule = $arguments['rule_id'] ?? null;
        if ($rule !== null && !in_array($rule, ['INT', 'INT_EXT'], true)) {
            throw new \InvalidArgumentException('rule_id must be INT or INT_EXT');
        }

        return $this->mercadoLivre()->setPricingAutomation(
            $this->mercadoLivreCompanyId($arguments),
            $this->mercadoLivreItemId($arguments),
            (float) $min,
            $max === null ? null : (float) $max,
            $rule
        );
    }

    private function mercadoLivreUploadItemClip(array $arguments): array
    {
        $filename = $arguments['filename'] ?? null;
        if (!is_string($filename) || preg_match('/\.(mp4|mov|mpeg|mpg|avi)$/i', trim($filename)) !== 1) {
            throw new \InvalidArgumentException('filename must end in .mp4, .mov, .mpeg or .avi');
        }
        $base64 = $arguments['video_base64'] ?? null;
        if (!is_string($base64) || trim($base64) === '') {
            throw new \InvalidArgumentException('video_base64 is required');
        }
        $content = base64_decode(trim($base64), true);
        if ($content === false || $content === '') {
            throw new \InvalidArgumentException('video_base64 is not valid base64');
        }
        if (strlen($content) > self::MERCADOLIVRE_CLIP_MAX_BYTES) {
            throw new \InvalidArgumentException('video exceeds the ' . (self::MERCADOLIVRE_CLIP_MAX_BYTES / 1048576) . ' MB MCP upload limit; compress it (MP4 H.264) and retry');
        }
        $siteId = $arguments['site_id'] ?? null;
        if ($siteId !== null && (!is_string($siteId) || preg_match('/^[A-Z]{3}$/', $siteId) !== 1)) {
            throw new \InvalidArgumentException('site_id must look like MLB');
        }

        return $this->mercadoLivre()->uploadItemClip(
            $this->mercadoLivreCompanyId($arguments),
            $this->mercadoLivreItemId($arguments),
            basename(trim($filename)),
            $content,
            $siteId
        );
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
