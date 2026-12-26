<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\McpBusinessTools;
use ControleOnline\Service\McpMercadoLivreProviderInterface;
use ControleOnline\Service\McpServerService;
use ControleOnline\Service\McpToolProviderInterface;
use ControleOnline\Service\McpWriteOperationProviderInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Mercado Livre read+write tools and the OAuth mcp:write gate (api-platform-mcp#230).
 */
final class McpMercadoLivreToolsTest extends TestCase
{
    private const NEW_WRITE_TOOLS = [
        'mercadolivre_create_item', 'mercadolivre_update_item', 'mercadolivre_update_item_description',
        'mercadolivre_update_item_status', 'mercadolivre_sync_item', 'mercadolivre_upload_item_clip',
        'mercadolivre_set_pricing_automation', 'mercadolivre_remove_pricing_automation', 'mercadolivre_optin_catalog_listing',
        'mercadolivre_add_item_to_promotion', 'mercadolivre_remove_item_from_promotion', 'mercadolivre_create_seller_campaign',
        'mercadolivre_update_ads_campaign', 'mercadolivre_sync_full_replenishment',
        'mercadolivre_answer_question', 'mercadolivre_block_question_buyer', 'mercadolivre_unblock_question_buyer', 'mercadolivre_send_pack_message',
        'mercadolivre_send_claim_message', 'mercadolivre_open_claim_dispute', 'mercadolivre_refund_claim', 'mercadolivre_partial_refund_claim', 'mercadolivre_allow_claim_return', 'mercadolivre_add_claim_shipping_evidence', 'mercadolivre_review_claim_return',
        'mercadolivre_add_pack_note', 'mercadolivre_get_shipment_label', 'mercadolivre_send_order_feedback', 'mercadolivre_reply_order_feedback',
        'mercadolivre_add_listing_picture', 'mercadolivre_remove_listing_picture', 'mercadolivre_reorder_listing_pictures', 'mercadolivre_add_listing_variation', 'mercadolivre_update_listing_variation', 'mercadolivre_remove_listing_variation', 'mercadolivre_set_listing_attributes', 'mercadolivre_change_listing_type',
        'mercadolivre_retry_notification', 'mercadolivre_reprocess_missed_feeds',
    ];

    public function testWritableServerListsReadAndWriteToolsWithStrictSchemas(): void
    {
        $tools = $this->toolsByName($this->service(new RecordingMercadoLivreProvider()));

        foreach (['mercadolivre_status', 'mercadolivre_search_orders', 'mercadolivre_get_category_attributes', 'mercadolivre_import_orders', ...self::NEW_WRITE_TOOLS] as $name) {
            self::assertArrayHasKey($name, $tools, $name);
            self::assertSame('object', $tools[$name]['inputSchema']['type']);
            self::assertFalse($tools[$name]['inputSchema']['additionalProperties'], $name);
            self::assertContains('company_id', $tools[$name]['inputSchema']['required'], $name);
        }

        $create = $tools['mercadolivre_create_item']['inputSchema'];
        self::assertSame(['company_id', 'item'], $create['required']);
        self::assertSame('object', $create['properties']['item']['type']);
        self::assertFalse($create['properties']['validate_only']['default']);
        self::assertTrue($create['properties']['pause_after_create']['default']);

        $update = $tools['mercadolivre_update_item']['inputSchema'];
        self::assertSame(['company_id', 'item_id', 'fields'], $update['required']);
        self::assertSame(McpBusinessTools::MERCADOLIVRE_UPDATABLE_FIELDS, array_keys($update['properties']['fields']['properties']));
        self::assertSame(['active', 'paused', 'closed'], $tools['mercadolivre_update_item_status']['inputSchema']['properties']['status']['enum']);
    }

    public function testReadOnlyServerHidesAndRejectsWriteTools(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = new McpServerService(true, null, new McpBusinessTools(mercadoLivreProvider: $provider));
        $tools = $this->toolsByName($service);

        self::assertArrayHasKey('mercadolivre_get_category_attributes', $tools);
        foreach (McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS as $write) {
            self::assertArrayNotHasKey($write, $tools);
            self::assertArrayHasKey('error', $this->call($service, $write, ['company_id' => 7, 'item_id' => 'MLB1']));
        }
        self::assertSame([], $provider->calls);
    }

    public function testListedReadToolsAreRoutable(): void
    {
        // search_orders/import_orders were listed but not routed before (Unknown tool).
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);

        $this->assertOk($this->call($service, 'mercadolivre_search_orders', ['company_id' => 7, 'limit' => 10]));
        $this->assertOk($this->call($service, 'mercadolivre_import_orders', ['company_id' => 7, 'limit' => 5]));
        $this->assertOk($this->call($service, 'mercadolivre_get_category_attributes', ['company_id' => 7, 'category_id' => 'MLB1234']));

        self::assertSame(['searchOrders', 'importOrders', 'getCategoryAttributes'], array_column($provider->calls, 0));
        self::assertSame([7, 'MLB1234'], $provider->calls[2][1]);
    }

    public function testPricingAutomationToolsReadAndWrite(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $tools = $this->toolsByName($service);

        self::assertArrayHasKey('mercadolivre_get_pricing_automation', $tools);
        self::assertNotContains('mercadolivre_get_pricing_automation', McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
        self::assertSame(['company_id', 'item_id', 'min_price'], $tools['mercadolivre_set_pricing_automation']['inputSchema']['required']);

        $this->assertOk($this->call($service, 'mercadolivre_get_pricing_automation', ['company_id' => 7, 'item_id' => 'MLB123']));
        self::assertSame(['getPricingAutomation', [7, 'MLB123']], $provider->calls[0]);

        $this->assertOk($this->call($service, 'mercadolivre_set_pricing_automation', ['company_id' => 7, 'item_id' => 'MLB123', 'min_price' => 99.9, 'max_price' => 120, 'rule_id' => 'INT']));
        self::assertSame(['setPricingAutomation', [7, 'MLB123', 99.9, 120.0, 'INT']], $provider->calls[1]);

        $this->assertOk($this->call($service, 'mercadolivre_set_pricing_automation', ['company_id' => 7, 'item_id' => 'MLB123', 'min_price' => 50]));
        self::assertSame([7, 'MLB123', 50.0, null, null], $provider->calls[2][1]);
    }

    public function testCatalogEligibilityReadAndOptInTools(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $tools = $this->toolsByName($service);

        self::assertNotContains('mercadolivre_get_catalog_eligibility', McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
        self::assertContains('mercadolivre_optin_catalog_listing', McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
        self::assertSame(['company_id', 'item_ids'], $tools['mercadolivre_get_catalog_eligibility']['inputSchema']['required']);
        self::assertSame(['company_id', 'item_id', 'catalog_product_id'], $tools['mercadolivre_optin_catalog_listing']['inputSchema']['required']);
        self::assertFalse($tools['mercadolivre_optin_catalog_listing']['inputSchema']['additionalProperties']);

        $this->assertOk($this->call($service, 'mercadolivre_get_catalog_eligibility', ['company_id' => 7, 'item_ids' => ['MLB1', 'MLB2', 'MLB1']]));
        self::assertSame(['getCatalogEligibility', [7, ['MLB1', 'MLB2']]], $provider->calls[0]);

        $this->assertOk($this->call($service, 'mercadolivre_optin_catalog_listing', ['company_id' => 7, 'item_id' => 'MLB1', 'catalog_product_id' => 'MLB555']));
        self::assertSame(['optInCatalogListing', [7, 'MLB1', 'MLB555', null]], $provider->calls[1]);
        $this->assertOk($this->call($service, 'mercadolivre_optin_catalog_listing', ['company_id' => 7, 'item_id' => 'MLB1', 'catalog_product_id' => 'MLB555', 'variation_id' => 99]));
        self::assertSame([7, 'MLB1', 'MLB555', 99], $provider->calls[2][1]);
    }

    public function testCatalogToolsRejectBadArgumentsAndOptInIsBlockedOnAReadOnlyServer(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);

        $this->assertToolError($this->call($service, 'mercadolivre_get_catalog_eligibility', ['company_id' => 7, 'item_ids' => []]), 'item_ids');
        $this->assertToolError($this->call($service, 'mercadolivre_get_catalog_eligibility', ['company_id' => 7, 'item_ids' => ['bad']]), 'item_ids');
        $this->assertToolError($this->call($service, 'mercadolivre_get_catalog_eligibility', ['company_id' => 7, 'item_ids' => 'MLB1']), 'item_ids');
        $this->assertToolError($this->call($service, 'mercadolivre_optin_catalog_listing', ['company_id' => 7, 'item_id' => 'MLB1', 'catalog_product_id' => 'x']), 'catalog_product_id');
        $this->assertToolError($this->call($service, 'mercadolivre_optin_catalog_listing', ['company_id' => 7, 'item_id' => 'MLB1', 'catalog_product_id' => 'MLB5', 'variation_id' => 0]), 'variation_id');
        self::assertSame([], $provider->calls);

        $readOnly = new McpServerService(true, null, new McpBusinessTools(mercadoLivreProvider: $provider));
        self::assertArrayHasKey('mercadolivre_get_catalog_eligibility', $this->toolsByName($readOnly));
        self::assertArrayNotHasKey('mercadolivre_optin_catalog_listing', $this->toolsByName($readOnly));
        self::assertArrayHasKey('error', $this->call($readOnly, 'mercadolivre_optin_catalog_listing', ['company_id' => 7, 'item_id' => 'MLB1', 'catalog_product_id' => 'MLB5']));
    }

    public function testPromotionToolsRouteToTheProviderAndValidateArguments(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $tools = $this->toolsByName($service);

        foreach (['mercadolivre_list_promotions', 'mercadolivre_get_promotion', 'mercadolivre_get_item_promotions'] as $read) {
            self::assertNotContains($read, McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
            self::assertArrayHasKey($read, $tools);
        }
        self::assertFalse($tools['mercadolivre_add_item_to_promotion']['inputSchema']['additionalProperties']);
        self::assertSame(['company_id', 'item_id', 'promotion_type', 'deal_price'], $tools['mercadolivre_add_item_to_promotion']['inputSchema']['required']);

        $this->assertOk($this->call($service, 'mercadolivre_list_promotions', ['company_id' => 7]));
        self::assertSame(['listPromotions', [7]], $provider->calls[0]);
        $this->assertOk($this->call($service, 'mercadolivre_get_promotion', ['company_id' => 7, 'promotion_id' => 'P-MLB1806015', 'promotion_type' => 'DEAL', 'status' => 'candidate']));
        self::assertSame(['getPromotion', [7, 'P-MLB1806015', 'DEAL', true, 'candidate', null, 50, null]], $provider->calls[1]);
        $this->assertOk($this->call($service, 'mercadolivre_get_item_promotions', ['company_id' => 7, 'item_id' => 'MLB1']));
        self::assertSame(['getItemPromotions', [7, 'MLB1']], $provider->calls[2]);

        $this->assertOk($this->call($service, 'mercadolivre_add_item_to_promotion', ['company_id' => 7, 'item_id' => 'MLB1', 'promotion_type' => 'DEAL', 'promotion_id' => 'P-MLB1', 'deal_price' => 80]));
        self::assertSame(['joinPromotion', [7, 'MLB1', ['promotion_type' => 'DEAL', 'deal_price' => 80, 'promotion_id' => 'P-MLB1']]], $provider->calls[3]);
        $this->assertOk($this->call($service, 'mercadolivre_add_item_to_promotion', ['company_id' => 7, 'item_id' => 'MLB1', 'promotion_type' => 'PRICE_DISCOUNT', 'deal_price' => 80, 'start_date' => '2026-12-23T00:00:00', 'finish_date' => '2026-12-30T00:00:00']));
        self::assertSame('2026-12-30T00:00:00', $provider->calls[4][1][2]['finish_date']);
        $this->assertOk($this->call($service, 'mercadolivre_remove_item_from_promotion', ['company_id' => 7, 'item_id' => 'MLB1', 'promotion_type' => 'PRICE_DISCOUNT']));
        self::assertSame(['leavePromotion', [7, 'MLB1', 'PRICE_DISCOUNT', null]], $provider->calls[5]);
        $this->assertOk($this->call($service, 'mercadolivre_create_seller_campaign', ['company_id' => 7, 'name' => 'Ano Novo', 'start_date' => '2026-12-23T00:00:00', 'finish_date' => '2026-12-26T00:00:00']));
        self::assertSame(['createSellerCampaign', [7, 'Ano Novo', '2026-12-23T00:00:00', '2026-12-26T00:00:00']], $provider->calls[6]);

        $calls = count($provider->calls);
        $this->assertToolError($this->call($service, 'mercadolivre_get_promotion', ['company_id' => 7, 'promotion_id' => 'x', 'promotion_type' => 'DEAL']), 'promotion_id');
        $this->assertToolError($this->call($service, 'mercadolivre_get_promotion', ['company_id' => 7, 'promotion_id' => 'P-MLB1', 'promotion_type' => 'NOPE']), 'promotion_type');
        $this->assertToolError($this->call($service, 'mercadolivre_add_item_to_promotion', ['company_id' => 7, 'item_id' => 'MLB1', 'promotion_type' => 'SMART', 'deal_price' => 80]), 'promotion_type');
        $this->assertToolError($this->call($service, 'mercadolivre_add_item_to_promotion', ['company_id' => 7, 'item_id' => 'MLB1', 'promotion_type' => 'DEAL', 'deal_price' => 80]), 'promotion_id');
        $this->assertToolError($this->call($service, 'mercadolivre_add_item_to_promotion', ['company_id' => 7, 'item_id' => 'MLB1', 'promotion_type' => 'DEAL', 'promotion_id' => 'P-MLB1', 'deal_price' => 0]), 'deal_price');
        $this->assertToolError($this->call($service, 'mercadolivre_add_item_to_promotion', ['company_id' => 7, 'item_id' => 'MLB1', 'promotion_type' => 'PRICE_DISCOUNT', 'deal_price' => 80, 'start_date' => '2026-12-23']), 'start_date');
        $this->assertToolError($this->call($service, 'mercadolivre_remove_item_from_promotion', ['company_id' => 7, 'item_id' => 'MLB1', 'promotion_type' => 'DEAL']), 'promotion_id');
        $this->assertToolError($this->call($service, 'mercadolivre_create_seller_campaign', ['company_id' => 7, 'name' => ' ', 'start_date' => '2026-12-23T00:00:00', 'finish_date' => '2026-12-26T00:00:00']), 'name');
        self::assertCount($calls, $provider->calls);

        $readOnly = new McpServerService(true, null, new McpBusinessTools(mercadoLivreProvider: $provider));
        $names = $this->toolsByName($readOnly);
        self::assertArrayHasKey('mercadolivre_get_item_promotions', $names);
        foreach (['mercadolivre_add_item_to_promotion', 'mercadolivre_remove_item_from_promotion', 'mercadolivre_create_seller_campaign'] as $write) {
            self::assertArrayNotHasKey($write, $names);
            self::assertArrayHasKey('error', $this->call($readOnly, $write, ['company_id' => 7, 'item_id' => 'MLB1', 'promotion_type' => 'PRICE_DISCOUNT', 'deal_price' => 80]));
        }
    }

    public function testAdsToolsRouteToTheProviderAndValidateArguments(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $tools = $this->toolsByName($service);

        foreach (['mercadolivre_list_ads_advertisers', 'mercadolivre_list_ads_campaigns', 'mercadolivre_get_ads_campaign', 'mercadolivre_list_ads_campaign_ads'] as $read) {
            self::assertNotContains($read, McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
            self::assertArrayHasKey($read, $tools);
        }
        self::assertFalse($tools['mercadolivre_update_ads_campaign']['inputSchema']['additionalProperties']);
        self::assertSame(['company_id', 'campaign_id'], $tools['mercadolivre_update_ads_campaign']['inputSchema']['required']);

        $this->assertOk($this->call($service, 'mercadolivre_list_ads_advertisers', ['company_id' => 7]));
        self::assertSame(['listAdsAdvertisers', [7]], $provider->calls[0]);
        $this->assertOk($this->call($service, 'mercadolivre_list_ads_campaigns', ['company_id' => 7, 'status' => 'active', 'date_from' => '2026-12-01', 'date_to' => '2026-12-20', 'metrics' => ['cost', 'roas'], 'summary' => true]));
        self::assertSame(['listAdsCampaigns', [7, null, 'active', '2026-12-01', '2026-12-20', ['cost', 'roas'], 50, 0, true]], $provider->calls[1]);
        $this->assertOk($this->call($service, 'mercadolivre_get_ads_campaign', ['company_id' => 7, 'campaign_id' => '355189450', 'advertiser_id' => '882927']));
        self::assertSame(['getAdsCampaign', [7, '355189450', '882927', null, null, null]], $provider->calls[2]);
        $this->assertOk($this->call($service, 'mercadolivre_list_ads_campaign_ads', ['company_id' => 7, 'campaign_id' => '355189450', 'status' => 'paused', 'limit' => 100]));
        self::assertSame(['listAdsCampaignAds', [7, '355189450', null, null, null, null, 'paused', 100, 0]], $provider->calls[3]);
        $this->assertOk($this->call($service, 'mercadolivre_update_ads_campaign', ['company_id' => 7, 'campaign_id' => '355189450', 'status' => 'paused', 'budget' => 80]));
        self::assertSame(['updateAdsCampaign', [7, '355189450', 'paused', 80.0, null]], $provider->calls[4]);
        $this->assertOk($this->call($service, 'mercadolivre_update_ads_campaign', ['company_id' => 7, 'campaign_id' => '355189450', 'status' => 'active']));
        self::assertSame(['updateAdsCampaign', [7, '355189450', 'active', null, null]], $provider->calls[5]);

        $calls = count($provider->calls);
        $this->assertToolError($this->call($service, 'mercadolivre_get_ads_campaign', ['company_id' => 7, 'campaign_id' => '12; DROP']), 'campaign_id');
        $this->assertToolError($this->call($service, 'mercadolivre_list_ads_campaigns', ['company_id' => 7, 'metrics' => ['clicks', 'drop']]), 'metric');
        $this->assertToolError($this->call($service, 'mercadolivre_list_ads_campaigns', ['company_id' => 7, 'date_from' => '01/12/2026']), 'date_from');
        $this->assertToolError($this->call($service, 'mercadolivre_list_ads_campaigns', ['company_id' => 7, 'limit' => 500]), 'limit');
        $this->assertToolError($this->call($service, 'mercadolivre_update_ads_campaign', ['company_id' => 7, 'campaign_id' => '355189450']), 'status');
        $this->assertToolError($this->call($service, 'mercadolivre_update_ads_campaign', ['company_id' => 7, 'campaign_id' => '355189450', 'status' => 'deleted']), 'status');
        $this->assertToolError($this->call($service, 'mercadolivre_update_ads_campaign', ['company_id' => 7, 'campaign_id' => '355189450', 'budget' => 0]), 'budget');
        $this->assertToolError($this->call($service, 'mercadolivre_update_ads_campaign', ['company_id' => 7, 'campaign_id' => '355189450', 'budget' => 'muito']), 'budget');
        self::assertCount($calls, $provider->calls);

        $readOnly = new McpServerService(true, null, new McpBusinessTools(mercadoLivreProvider: $provider));
        $names = $this->toolsByName($readOnly);
        self::assertArrayHasKey('mercadolivre_list_ads_campaigns', $names);
        self::assertArrayNotHasKey('mercadolivre_update_ads_campaign', $names);
        self::assertArrayHasKey('error', $this->call($readOnly, 'mercadolivre_update_ads_campaign', ['company_id' => 7, 'campaign_id' => '355189450', 'status' => 'paused']));
        self::assertCount($calls, $provider->calls);
    }

    public function testFullToolsRouteToTheProviderAndValidateArguments(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $tools = $this->toolsByName($service);

        foreach (['mercadolivre_get_full_stock', 'mercadolivre_list_full_operations', 'mercadolivre_get_full_operation', 'mercadolivre_get_full_replenishment', 'mercadolivre_get_full_report', 'mercadolivre_get_full_stock_age'] as $read) {
            self::assertNotContains($read, McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
            self::assertArrayHasKey($read, $tools);
        }
        self::assertFalse($tools['mercadolivre_sync_full_replenishment']['inputSchema']['additionalProperties']);
        self::assertSame(['company_id'], $tools['mercadolivre_sync_full_replenishment']['inputSchema']['required']);

        $this->assertOk($this->call($service, 'mercadolivre_get_full_stock', ['company_id' => 7, 'item_id' => 'MLB1557246024']));
        self::assertSame(['getFullStock', [7, 'MLB1557246024', null, true]], $provider->calls[0]);
        $this->assertOk($this->call($service, 'mercadolivre_get_full_stock', ['company_id' => 7, 'inventory_ids' => ['LCQI05831', 'YLXH33638'], 'conditions' => false]));
        self::assertSame(['getFullStock', [7, null, 'LCQI05831,YLXH33638', false]], $provider->calls[1]);
        $this->assertOk($this->call($service, 'mercadolivre_list_full_operations', ['company_id' => 7, 'inventory_id' => 'LCQI05831', 'date_from' => '2026-12-01', 'date_to' => '2026-12-20', 'type' => 'inbound_reception', 'limit' => 50, 'scroll' => 'abc==']));
        self::assertSame(['listFullOperations', [7, 'LCQI05831', '2026-12-01', '2026-12-20', 'inbound_reception', 50, 'abc==']], $provider->calls[2]);
        $this->assertOk($this->call($service, 'mercadolivre_get_full_operation', ['company_id' => 7, 'operation_id' => '329663159']));
        self::assertSame(['getFullOperation', [7, '329663159']], $provider->calls[3]);
        $this->assertOk($this->call($service, 'mercadolivre_get_full_replenishment', ['company_id' => 7, 'shipping_urgency' => ['URGENT', 'THIS_WEEK'], 'product_tags' => ['STAR_PRODUCTS'], 'limit' => 5]));
        self::assertSame(['getFullReplenishment', [7, null, 'BR', 'URGENT,THIS_WEEK', 'STAR_PRODUCTS', 5, 0]], $provider->calls[4]);
        $this->assertOk($this->call($service, 'mercadolivre_get_full_replenishment', ['company_id' => 7, 'user_product_id' => 'MLBU763575079']));
        self::assertSame(['getFullReplenishment', [7, 'MLBU763575079', 'BR', null, null, 20, 0]], $provider->calls[5]);
        $this->assertOk($this->call($service, 'mercadolivre_get_full_report', ['company_id' => 7, 'country' => 'BR']));
        self::assertSame(['getFullReport', [7, 'BR', null, null, 20, 0]], $provider->calls[6]);
        $this->assertOk($this->call($service, 'mercadolivre_get_full_stock_age', ['company_id' => 7, 'inventory_id' => 'LCQI05831', 'rates' => ['91-180' => 1.5, '181-270' => 3]]));
        self::assertSame(['getFullStockAge', [7, 'LCQI05831', ['91-180' => 1.5, '181-270' => 3]]], $provider->calls[7]);
        $this->assertOk($this->call($service, 'mercadolivre_sync_full_replenishment', ['company_id' => 7]));
        self::assertSame(['syncFullReplenishment', [7, 'BR']], $provider->calls[8]);

        $calls = count($provider->calls);
        $this->assertToolError($this->call($service, 'mercadolivre_get_full_stock', ['company_id' => 7]), 'item_id');
        $this->assertToolError($this->call($service, 'mercadolivre_get_full_stock', ['company_id' => 7, 'item_id' => '../x']), 'item_id');
        $this->assertToolError($this->call($service, 'mercadolivre_get_full_stock', ['company_id' => 7, 'inventory_ids' => ['a/b']]), 'inventory_id');
        $this->assertToolError($this->call($service, 'mercadolivre_list_full_operations', ['company_id' => 7, 'inventory_id' => 'LCQI05831', 'date_from' => '01/12/2026']), 'date_from');
        $this->assertToolError($this->call($service, 'mercadolivre_list_full_operations', ['company_id' => 7]), 'inventory_id');
        $this->assertToolError($this->call($service, 'mercadolivre_get_full_operation', ['company_id' => 7, 'operation_id' => '12;x']), 'operation_id');
        $this->assertToolError($this->call($service, 'mercadolivre_get_full_replenishment', ['company_id' => 7, 'shipping_urgency' => ['SOON']]), 'shipping_urgency');
        $this->assertToolError($this->call($service, 'mercadolivre_get_full_replenishment', ['company_id' => 7, 'user_product_id' => 'MLB1']), 'user_product_id');
        $this->assertToolError($this->call($service, 'mercadolivre_get_full_report', ['company_id' => 7, 'limit' => 100]), 'limit');
        $this->assertToolError($this->call($service, 'mercadolivre_get_full_report', ['company_id' => 7, 'country' => 'br']), 'country');
        $this->assertToolError($this->call($service, 'mercadolivre_get_full_stock_age', ['company_id' => 7, 'inventory_id' => 'LCQI05831', 'rates' => ['999' => 1]]), 'rates');
        $this->assertToolError($this->call($service, 'mercadolivre_get_full_stock_age', ['company_id' => 7, 'inventory_id' => 'LCQI05831', 'rates' => ['0-30' => 5000]]), 'rates');
        self::assertCount($calls, $provider->calls);

        $readOnly = new McpServerService(true, null, new McpBusinessTools(mercadoLivreProvider: $provider));
        $names = $this->toolsByName($readOnly);
        self::assertArrayHasKey('mercadolivre_get_full_report', $names);
        self::assertArrayNotHasKey('mercadolivre_sync_full_replenishment', $names);
        self::assertArrayHasKey('error', $this->call($readOnly, 'mercadolivre_sync_full_replenishment', ['company_id' => 7]));
        self::assertCount($calls, $provider->calls);
    }

    public function testQuestionAndMessageToolsRouteToTheProviderAndValidateArguments(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $tools = $this->toolsByName($service);

        foreach (['mercadolivre_list_questions', 'mercadolivre_get_question', 'mercadolivre_list_question_blocklist', 'mercadolivre_list_unread_messages', 'mercadolivre_get_pack_messages'] as $read) {
            self::assertNotContains($read, McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
            self::assertArrayHasKey($read, $tools);
        }
        foreach (['mercadolivre_answer_question', 'mercadolivre_block_question_buyer', 'mercadolivre_unblock_question_buyer', 'mercadolivre_send_pack_message'] as $write) {
            self::assertContains($write, McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
            self::assertFalse($tools[$write]['inputSchema']['additionalProperties']);
        }
        self::assertSame(2000, $tools['mercadolivre_answer_question']['inputSchema']['properties']['text']['maxLength']);
        self::assertSame(350, $tools['mercadolivre_send_pack_message']['inputSchema']['properties']['text']['maxLength']);

        $this->assertOk($this->call($service, 'mercadolivre_list_questions', ['company_id' => 7, 'status' => 'UNANSWERED', 'item_id' => 'MLB1623490410', 'from_user_id' => '555', 'limit' => 10]));
        self::assertSame(['listQuestions', [7, 'UNANSWERED', 'MLB1623490410', '555', 10, 0, 'DESC']], $provider->calls[0]);
        $this->assertOk($this->call($service, 'mercadolivre_get_question', ['company_id' => 7, 'question_id' => '11436370259']));
        self::assertSame(['getQuestion', [7, '11436370259']], $provider->calls[1]);
        $this->assertOk($this->call($service, 'mercadolivre_answer_question', ['company_id' => 7, 'question_id' => '11436370259', 'text' => '  Temos sim.  ']));
        self::assertSame(['answerQuestion', [7, '11436370259', 'Temos sim.']], $provider->calls[2]);
        $this->assertOk($this->call($service, 'mercadolivre_list_question_blocklist', ['company_id' => 7]));
        self::assertSame(['listQuestionBlocklist', [7, 50, 0]], $provider->calls[3]);
        $this->assertOk($this->call($service, 'mercadolivre_block_question_buyer', ['company_id' => 7, 'buyer_id' => '555']));
        self::assertSame(['blockQuestionBuyer', [7, '555']], $provider->calls[4]);
        $this->assertOk($this->call($service, 'mercadolivre_unblock_question_buyer', ['company_id' => 7, 'buyer_id' => '555']));
        self::assertSame(['unblockQuestionBuyer', [7, '555']], $provider->calls[5]);
        $this->assertOk($this->call($service, 'mercadolivre_list_unread_messages', ['company_id' => 7]));
        self::assertSame(['listUnreadMessages', [7]], $provider->calls[6]);
        $this->assertOk($this->call($service, 'mercadolivre_get_pack_messages', ['company_id' => 7, 'pack_id' => '2000001', 'limit' => 20]));
        self::assertSame(['getPackMessages', [7, '2000001', 20, 0]], $provider->calls[7]);
        $this->assertOk($this->call($service, 'mercadolivre_send_pack_message', ['company_id' => 7, 'pack_id' => '2000001', 'text' => 'Seu pedido saiu hoje.']));
        self::assertSame(['sendPackMessage', [7, '2000001', 'Seu pedido saiu hoje.']], $provider->calls[8]);

        $calls = count($provider->calls);
        $this->assertToolError($this->call($service, 'mercadolivre_list_questions', ['company_id' => 7, 'status' => 'WEIRD']), 'status');
        $this->assertToolError($this->call($service, 'mercadolivre_list_questions', ['company_id' => 7, 'item_id' => '../x']), 'item_id');
        $this->assertToolError($this->call($service, 'mercadolivre_list_questions', ['company_id' => 7, 'from_user_id' => 'a']), 'from_user_id');
        $this->assertToolError($this->call($service, 'mercadolivre_list_questions', ['company_id' => 7, 'limit' => 500]), 'limit');
        $this->assertToolError($this->call($service, 'mercadolivre_get_question', ['company_id' => 7, 'question_id' => '1;2']), 'question_id');
        $this->assertToolError($this->call($service, 'mercadolivre_answer_question', ['company_id' => 7, 'question_id' => '1', 'text' => '   ']), 'text');
        $this->assertToolError($this->call($service, 'mercadolivre_answer_question', ['company_id' => 7, 'question_id' => '1', 'text' => str_repeat('a', 2001)]), 'text');
        $this->assertToolError($this->call($service, 'mercadolivre_block_question_buyer', ['company_id' => 7, 'buyer_id' => '0']), 'buyer_id');
        $this->assertToolError($this->call($service, 'mercadolivre_get_pack_messages', ['company_id' => 7, 'pack_id' => 'x']), 'pack_id');
        $this->assertToolError($this->call($service, 'mercadolivre_send_pack_message', ['company_id' => 7, 'pack_id' => '2000001', 'text' => str_repeat('a', 351)]), 'text');
        $this->assertToolError($this->call($service, 'mercadolivre_send_pack_message', ['company_id' => 7, 'pack_id' => '2000001']), 'text');
        self::assertCount($calls, $provider->calls);

        $readOnly = new McpServerService(true, null, new McpBusinessTools(mercadoLivreProvider: $provider));
        $names = $this->toolsByName($readOnly);
        self::assertArrayHasKey('mercadolivre_get_pack_messages', $names);
        foreach (['mercadolivre_answer_question', 'mercadolivre_block_question_buyer', 'mercadolivre_unblock_question_buyer', 'mercadolivre_send_pack_message'] as $write) {
            self::assertArrayNotHasKey($write, $names);
            self::assertArrayHasKey('error', $this->call($readOnly, $write, ['company_id' => 7, 'question_id' => '1', 'buyer_id' => '5', 'pack_id' => '1', 'text' => 'x']));
        }
        self::assertCount($calls, $provider->calls);
    }

    public function testListingToolsRouteToTheProviderValidateArgumentsAndRequireConfirmation(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $tools = $this->toolsByName($service);
        $last = static fn (): array => $provider->calls[array_key_last($provider->calls)];

        $reads = ['mercadolivre_get_listings_batch', 'mercadolivre_get_listing_variations', 'mercadolivre_get_listing_pictures', 'mercadolivre_get_listing_attributes', 'mercadolivre_get_listing_quality', 'mercadolivre_get_listing_infractions', 'mercadolivre_get_listing_moderation', 'mercadolivre_get_listing_types', 'mercadolivre_get_listing_visits'];
        $writes = ['mercadolivre_add_listing_picture', 'mercadolivre_remove_listing_picture', 'mercadolivre_reorder_listing_pictures', 'mercadolivre_add_listing_variation', 'mercadolivre_update_listing_variation', 'mercadolivre_remove_listing_variation', 'mercadolivre_set_listing_attributes', 'mercadolivre_change_listing_type'];
        foreach ($reads as $read) {
            self::assertNotContains($read, McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
            self::assertFalse($tools[$read]['inputSchema']['additionalProperties'], $read);
        }
        foreach ($writes as $write) {
            self::assertContains($write, McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
            self::assertFalse($tools[$write]['inputSchema']['additionalProperties'], $write);
        }
        self::assertTrue($tools['mercadolivre_change_listing_type']['inputSchema']['properties']['confirm']['const']);
        self::assertSame(20, $tools['mercadolivre_get_listings_batch']['inputSchema']['properties']['item_ids']['maxItems']);

        $this->assertOk($this->call($service, 'mercadolivre_get_listings_batch', ['company_id' => 7, 'item_ids' => ['MLB1234567890', 'MLB1234567891'], 'include' => ['quality', 'visits']]));
        self::assertSame(['getListingsBatch', [7, ['MLB1234567890', 'MLB1234567891'], ['quality', 'visits']]], $last());
        foreach (['getListingVariations' => 'variations', 'getListingPictures' => 'pictures', 'getListingAttributes' => 'attributes', 'getListingQuality' => 'quality', 'getListingModeration' => 'moderation', 'getListingTypes' => 'types'] as $method => $suffix) {
            $this->assertOk($this->call($service, 'mercadolivre_get_listing_' . $suffix, ['company_id' => 7, 'item_id' => 'MLB1234567890']));
            self::assertSame([$method, [7, 'MLB1234567890']], $last());
        }
        $this->assertOk($this->call($service, 'mercadolivre_get_listing_infractions', ['company_id' => 7]));
        self::assertSame(['getListingInfractions', [7, null, null, null, 20, 0]], $last());
        $this->assertOk($this->call($service, 'mercadolivre_get_listing_infractions', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'since' => '2026-01-01', 'limit' => 5]));
        self::assertSame(['getListingInfractions', [7, 'MLB1234567890', '2026-01-01', null, 5, 0]], $last());
        $this->assertOk($this->call($service, 'mercadolivre_get_listing_visits', ['company_id' => 7, 'item_id' => 'MLB1234567890']));
        self::assertSame(['getListingVisits', [7, 'MLB1234567890', 30, null]], $last());
        $this->assertToolError($this->call($service, 'mercadolivre_get_listing_visits', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'last' => 151]), 'last');
        $this->assertToolError($this->call($service, 'mercadolivre_get_listing_infractions', ['company_id' => 7, 'since' => '01/01/2026']), 'since');
        $this->assertToolError($this->call($service, 'mercadolivre_get_listings_batch', ['company_id' => 7, 'item_ids' => []]), 'item_ids');
        $this->assertToolError($this->call($service, 'mercadolivre_get_listings_batch', ['company_id' => 7, 'item_ids' => ['MLB1234567890'], 'include' => ['x']]), 'include');

        $this->assertOk($this->call($service, 'mercadolivre_add_listing_picture', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'source' => ' https://cdn.example.com/a.jpg ']));
        self::assertSame(['addListingPicture', [7, 'MLB1234567890', 'https://cdn.example.com/a.jpg', null]], $last());
        $this->assertToolError($this->call($service, 'mercadolivre_add_listing_picture', ['company_id' => 7, 'item_id' => 'MLB1234567890']), 'only one');
        $this->assertToolError($this->call($service, 'mercadolivre_add_listing_picture', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'source' => 'https://x/a.jpg', 'picture_id' => 'PIC-0001']), 'only one');
        $this->assertOk($this->call($service, 'mercadolivre_remove_listing_picture', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'picture_id' => 'PIC-0001']));
        self::assertSame(['removeListingPicture', [7, 'MLB1234567890', 'PIC-0001']], $last());
        $this->assertOk($this->call($service, 'mercadolivre_reorder_listing_pictures', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'picture_ids' => ['PIC-0002', 'PIC-0001']]));
        self::assertSame(['reorderListingPictures', [7, 'MLB1234567890', ['PIC-0002', 'PIC-0001']]], $last());
        $this->assertToolError($this->call($service, 'mercadolivre_reorder_listing_pictures', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'picture_ids' => []]), 'picture_ids');

        $variation = ['attribute_combinations' => [['id' => 'COLOR', 'value_id' => '52999']], 'price' => 60.5, 'available_quantity' => 4, 'picture_ids' => ['PIC-0001']];
        $this->assertOk($this->call($service, 'mercadolivre_add_listing_variation', ['company_id' => 7, 'item_id' => 'MLB1234567890'] + $variation));
        self::assertSame(['addListingVariation', [7, 'MLB1234567890', $variation]], $last());
        $this->assertToolError($this->call($service, 'mercadolivre_add_listing_variation', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'price' => 0] + $variation), 'price');
        $this->assertToolError($this->call($service, 'mercadolivre_add_listing_variation', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'price' => 10]), 'attribute_combinations');
        $this->assertOk($this->call($service, 'mercadolivre_update_listing_variation', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'variation_id' => '111', 'price' => 55, 'confirm' => true]));
        self::assertSame(['updateListingVariation', [7, 'MLB1234567890', '111', ['price' => 55], true]], $last());
        $this->assertToolError($this->call($service, 'mercadolivre_update_listing_variation', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'variation_id' => '111']), 'send price');
        $this->assertToolError($this->call($service, 'mercadolivre_update_listing_variation', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'variation_id' => '111', 'available_quantity' => -1]), 'available_quantity');
        $this->assertOk($this->call($service, 'mercadolivre_remove_listing_variation', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'variation_id' => '111']));
        self::assertSame(['removeListingVariation', [7, 'MLB1234567890', '111', false]], $last());
        $this->assertOk($this->call($service, 'mercadolivre_remove_listing_variation', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'variation_id' => '111', 'confirm' => true]));
        self::assertSame(['removeListingVariation', [7, 'MLB1234567890', '111', true]], $last());
        $this->assertOk($this->call($service, 'mercadolivre_set_listing_attributes', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'attributes' => [['id' => 'MODEL', 'value_name' => 'Z10']]]));
        self::assertSame(['setListingAttributes', [7, 'MLB1234567890', [['id' => 'MODEL', 'value_name' => 'Z10']], false]], $last());
        $this->assertToolError($this->call($service, 'mercadolivre_set_listing_attributes', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'attributes' => [['id' => 'model']]]), 'capital');
        $count = count($provider->calls);
        $this->assertToolError($this->call($service, 'mercadolivre_change_listing_type', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'listing_type_id' => 'gold_pro']), 'confirm');
        self::assertCount($count, $provider->calls);
        $this->assertOk($this->call($service, 'mercadolivre_change_listing_type', ['company_id' => 7, 'item_id' => 'MLB1234567890', 'listing_type_id' => 'gold_pro', 'confirm' => true]));
        self::assertSame(['changeListingType', [7, 'MLB1234567890', 'gold_pro', true]], $last());
    }

    public function testNotificationToolsRouteToTheProviderAndValidateArguments(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $tools = $this->toolsByName($service);
        $last = static fn (): array => $provider->calls[array_key_last($provider->calls)];

        foreach (['mercadolivre_get_notification_topics', 'mercadolivre_list_notifications', 'mercadolivre_get_notification', 'mercadolivre_get_missed_feeds'] as $read) {
            self::assertNotContains($read, McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
            self::assertFalse($tools[$read]['inputSchema']['additionalProperties'], $read);
            self::assertContains('company_id', $tools[$read]['inputSchema']['required'], $read);
        }
        foreach (['mercadolivre_retry_notification', 'mercadolivre_reprocess_missed_feeds'] as $write) {
            self::assertContains($write, McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
            self::assertFalse($tools[$write]['inputSchema']['additionalProperties'], $write);
        }

        $this->assertOk($this->call($service, 'mercadolivre_get_notification_topics', ['company_id' => 7]));
        self::assertSame(['getNotificationTopics', [7, 7]], $last());
        $this->assertOk($this->call($service, 'mercadolivre_list_notifications', ['company_id' => 7]));
        self::assertSame(['listNotifications', [7, null, null, false, null, 30, 0]], $last());
        $this->assertOk($this->call($service, 'mercadolivre_list_notifications', ['company_id' => 7, 'topic' => 'post_purchase', 'status' => 'error', 'attention_only' => true, 'since' => '2026-12-01', 'limit' => 10, 'offset' => 20]));
        self::assertSame(['listNotifications', [7, 'post_purchase', 'error', true, '2026-12-01', 10, 20]], $last());
        $this->assertToolError($this->call($service, 'mercadolivre_list_notifications', ['company_id' => 7, 'status' => 'done']), 'status');
        $this->assertToolError($this->call($service, 'mercadolivre_list_notifications', ['company_id' => 7, 'topic' => 'a b']), 'topic');
        $this->assertToolError($this->call($service, 'mercadolivre_list_notifications', ['company_id' => 7, 'limit' => 101]), 'limit');
        $this->assertToolError($this->call($service, 'mercadolivre_list_notifications', ['company_id' => 7, 'since' => '22/12/2026']), 'since');
        $this->assertOk($this->call($service, 'mercadolivre_get_notification', ['company_id' => 7, 'event_id' => '563255']));
        self::assertSame(['getNotification', [7, '563255']], $last());
        $this->assertToolError($this->call($service, 'mercadolivre_get_notification', ['company_id' => 7, 'event_id' => '0']), 'event_id');
        $this->assertOk($this->call($service, 'mercadolivre_get_missed_feeds', ['company_id' => 7, 'topic' => 'orders_v2']));
        self::assertSame(['getMissedFeeds', [7, 'orders_v2', 50, 0]], $last());
        $this->assertOk($this->call($service, 'mercadolivre_retry_notification', ['company_id' => 7, 'event_id' => '563255']));
        self::assertSame(['retryNotification', [7, '563255']], $last());
        $this->assertOk($this->call($service, 'mercadolivre_reprocess_missed_feeds', ['company_id' => 7]));
        self::assertSame(['reprocessMissedFeeds', [7, null]], $last());
        $this->assertOk($this->call($service, 'mercadolivre_reprocess_missed_feeds', ['company_id' => 7, 'topic' => 'questions']));
        self::assertSame(['reprocessMissedFeeds', [7, 'questions']], $last());
    }

    public function testSalesToolsRouteToTheProviderRequireConfirmationAndValidateArguments(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $tools = $this->toolsByName($service);

        $reads = ['mercadolivre_get_order_payments', 'mercadolivre_get_order_discounts', 'mercadolivre_get_order_shipments', 'mercadolivre_get_order_feedback', 'mercadolivre_get_pack', 'mercadolivre_list_pack_notes', 'mercadolivre_get_shipment', 'mercadolivre_list_pending_shipments', 'mercadolivre_list_billing_periods', 'mercadolivre_get_billing_payments', 'mercadolivre_get_billing_payment_charges'];
        $writes = ['mercadolivre_add_pack_note', 'mercadolivre_get_shipment_label', 'mercadolivre_send_order_feedback', 'mercadolivre_reply_order_feedback'];
        foreach ($reads as $read) {
            self::assertNotContains($read, McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
            self::assertArrayHasKey($read, $tools);
            self::assertFalse($tools[$read]['inputSchema']['additionalProperties'], $read);
            self::assertContains('company_id', $tools[$read]['inputSchema']['required'], $read);
        }
        foreach ($writes as $write) {
            self::assertContains($write, McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
            self::assertFalse($tools[$write]['inputSchema']['additionalProperties'], $write);
        }
        self::assertContains('confirm', $tools['mercadolivre_send_order_feedback']['inputSchema']['required']);
        self::assertTrue($tools['mercadolivre_send_order_feedback']['inputSchema']['properties']['confirm']['const']);
        self::assertSame(300, $tools['mercadolivre_add_pack_note']['inputSchema']['properties']['note']['maxLength']);

        foreach (['mercadolivre_get_order_payments' => 'getOrderPayments', 'mercadolivre_get_order_discounts' => 'getOrderDiscounts', 'mercadolivre_get_order_shipments' => 'getOrderShipments', 'mercadolivre_get_order_feedback' => 'getOrderFeedback'] as $tool => $method) {
            $this->assertOk($this->call($service, $tool, ['company_id' => 7, 'order_id' => '2000008026430162']));
            self::assertSame([$method, [7, '2000008026430162']], $provider->calls[array_key_last($provider->calls)]);
        }
        $this->assertOk($this->call($service, 'mercadolivre_get_pack', ['company_id' => 7, 'pack_id' => '2000008026430163']));
        self::assertSame(['getPack', [7, '2000008026430163']], $provider->calls[array_key_last($provider->calls)]);
        $this->assertOk($this->call($service, 'mercadolivre_list_pack_notes', ['company_id' => 7, 'pack_id' => '2000008026430163']));
        self::assertSame(['listPackNotes', [7, '2000008026430163']], $provider->calls[array_key_last($provider->calls)]);
        $this->assertOk($this->call($service, 'mercadolivre_add_pack_note', ['company_id' => 7, 'pack_id' => '2000008026430163', 'note' => '  Cliente pediu embalagem extra.  ']));
        self::assertSame(['addPackNote', [7, '2000008026430163', 'Cliente pediu embalagem extra.']], $provider->calls[array_key_last($provider->calls)]);
        $this->assertOk($this->call($service, 'mercadolivre_get_shipment', ['company_id' => 7, 'shipment_id' => '44556677889']));
        self::assertSame(['getShipment', [7, '44556677889']], $provider->calls[array_key_last($provider->calls)]);
        $this->assertOk($this->call($service, 'mercadolivre_get_shipment_label', ['company_id' => 7, 'shipment_id' => '44556677889']));
        self::assertSame(['getShipmentLabel', [7, '44556677889', 'pdf']], $provider->calls[array_key_last($provider->calls)]);
        $this->assertOk($this->call($service, 'mercadolivre_get_shipment_label', ['company_id' => 7, 'shipment_id' => '44556677889', 'response_type' => 'zpl2']));
        self::assertSame(['getShipmentLabel', [7, '44556677889', 'zpl2']], $provider->calls[array_key_last($provider->calls)]);
        $this->assertOk($this->call($service, 'mercadolivre_list_pending_shipments', ['company_id' => 7]));
        self::assertSame(['listPendingShipments', [7, false]], $provider->calls[array_key_last($provider->calls)]);
        $this->assertOk($this->call($service, 'mercadolivre_list_pending_shipments', ['company_id' => 7, 'refresh' => true]));
        self::assertSame(['listPendingShipments', [7, true]], $provider->calls[array_key_last($provider->calls)]);
        $this->assertOk($this->call($service, 'mercadolivre_send_order_feedback', ['company_id' => 7, 'order_id' => '2000008026430162', 'fulfilled' => true, 'rating' => 'positive', 'message' => ' Obrigado ', 'confirm' => true]));
        self::assertSame(['sendOrderFeedback', [7, '2000008026430162', true, 'positive', 'Obrigado', null, null, true]], $provider->calls[array_key_last($provider->calls)]);
        $this->assertOk($this->call($service, 'mercadolivre_send_order_feedback', ['company_id' => 7, 'order_id' => '2000008026430162', 'fulfilled' => false, 'rating' => 'neutral', 'reason' => 'OUT_OF_STOCK', 'restock_item' => false, 'confirm' => true]));
        self::assertSame(['sendOrderFeedback', [7, '2000008026430162', false, 'neutral', null, 'OUT_OF_STOCK', false, true]], $provider->calls[array_key_last($provider->calls)]);
        $this->assertOk($this->call($service, 'mercadolivre_reply_order_feedback', ['company_id' => 7, 'order_id' => '2000008026430162', 'reply' => ' Obrigado! ']));
        self::assertSame(['replyOrderFeedback', [7, '2000008026430162', 'Obrigado!']], $provider->calls[array_key_last($provider->calls)]);
        $this->assertOk($this->call($service, 'mercadolivre_list_billing_periods', ['company_id' => 7]));
        self::assertSame(['listBillingPeriods', [7, 12, 0]], $provider->calls[array_key_last($provider->calls)]);
        $this->assertOk($this->call($service, 'mercadolivre_get_billing_payments', ['company_id' => 7, 'period_key' => '2026-11-01', 'limit' => 20]));
        self::assertSame(['getBillingPayments', [7, '2026-11-01', 20, 0]], $provider->calls[array_key_last($provider->calls)]);
        $this->assertOk($this->call($service, 'mercadolivre_get_billing_payment_charges', ['company_id' => 7, 'payment_id' => 'abc1_2']));
        self::assertSame(['getBillingPaymentCharges', [7, 'abc1_2', 100, 0]], $provider->calls[array_key_last($provider->calls)]);

        $calls = count($provider->calls);
        $this->assertToolError($this->call($service, 'mercadolivre_get_order_payments', ['company_id' => 7, 'order_id' => '1;2']), 'order_id');
        $this->assertToolError($this->call($service, 'mercadolivre_get_pack', ['company_id' => 7, 'pack_id' => 'x']), 'pack_id');
        $this->assertToolError($this->call($service, 'mercadolivre_get_shipment', ['company_id' => 7, 'shipment_id' => '0']), 'shipment_id');
        $this->assertToolError($this->call($service, 'mercadolivre_add_pack_note', ['company_id' => 7, 'pack_id' => '1', 'note' => str_repeat('a', 301)]), 'note');
        $this->assertToolError($this->call($service, 'mercadolivre_add_pack_note', ['company_id' => 7, 'pack_id' => '1', 'note' => '  ']), 'note');
        $this->assertToolError($this->call($service, 'mercadolivre_get_shipment_label', ['company_id' => 7, 'shipment_id' => '1', 'response_type' => 'png']), 'response_type');
        $this->assertToolError($this->call($service, 'mercadolivre_list_pending_shipments', ['company_id' => 7, 'refresh' => 'yes']), 'refresh');
        $this->assertToolError($this->call($service, 'mercadolivre_send_order_feedback', ['company_id' => 7, 'order_id' => '1', 'fulfilled' => true, 'rating' => 'positive']), 'confirm');
        $this->assertToolError($this->call($service, 'mercadolivre_send_order_feedback', ['company_id' => 7, 'order_id' => '1', 'fulfilled' => true, 'rating' => 'positive', 'confirm' => 'true']), 'confirm');
        $this->assertToolError($this->call($service, 'mercadolivre_send_order_feedback', ['company_id' => 7, 'order_id' => '1', 'fulfilled' => true, 'rating' => 'great', 'confirm' => true]), 'rating');
        $this->assertToolError($this->call($service, 'mercadolivre_send_order_feedback', ['company_id' => 7, 'order_id' => '1', 'fulfilled' => false, 'rating' => 'neutral', 'confirm' => true]), 'reason');
        $this->assertToolError($this->call($service, 'mercadolivre_send_order_feedback', ['company_id' => 7, 'order_id' => '1', 'fulfilled' => 'no', 'rating' => 'neutral', 'confirm' => true]), 'fulfilled');
        $this->assertToolError($this->call($service, 'mercadolivre_reply_order_feedback', ['company_id' => 7, 'order_id' => '1', 'reply' => str_repeat('a', 161)]), 'reply');
        $this->assertToolError($this->call($service, 'mercadolivre_list_billing_periods', ['company_id' => 7, 'limit' => 25]), 'limit');
        $this->assertToolError($this->call($service, 'mercadolivre_get_billing_payments', ['company_id' => 7, 'period_key' => '2026-11']), 'period_key');
        $this->assertToolError($this->call($service, 'mercadolivre_get_billing_payment_charges', ['company_id' => 7, 'payment_id' => 'a/../b']), 'payment_id');
        self::assertCount($calls, $provider->calls);

        $readOnly = new McpServerService(true, null, new McpBusinessTools(mercadoLivreProvider: $provider));
        $names = $this->toolsByName($readOnly);
        foreach ($reads as $read) {
            self::assertArrayHasKey($read, $names);
        }
        foreach ($writes as $write) {
            self::assertArrayNotHasKey($write, $names);
            self::assertArrayHasKey('error', $this->call($readOnly, $write, ['company_id' => 7, 'order_id' => '1', 'pack_id' => '1', 'shipment_id' => '1', 'note' => 'x', 'reply' => 'x', 'fulfilled' => true, 'rating' => 'positive', 'confirm' => true]));
        }
        self::assertCount($calls, $provider->calls);
    }

    public function testClaimToolsRouteToTheProviderRequireConfirmationAndValidateArguments(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $tools = $this->toolsByName($service);

        $reads = ['mercadolivre_list_claims', 'mercadolivre_get_claim', 'mercadolivre_get_claim_messages', 'mercadolivre_get_claim_evidences', 'mercadolivre_get_claim_history', 'mercadolivre_get_claim_resolutions', 'mercadolivre_get_claim_return', 'mercadolivre_list_return_reasons'];
        $writes = ['mercadolivre_send_claim_message', 'mercadolivre_open_claim_dispute', 'mercadolivre_refund_claim', 'mercadolivre_partial_refund_claim', 'mercadolivre_allow_claim_return', 'mercadolivre_add_claim_shipping_evidence', 'mercadolivre_review_claim_return'];
        foreach ($reads as $read) {
            self::assertNotContains($read, McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
            self::assertArrayHasKey($read, $tools);
            self::assertFalse($tools[$read]['inputSchema']['additionalProperties'], $read);
        }
        foreach ($writes as $write) {
            self::assertContains($write, McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);
            self::assertFalse($tools[$write]['inputSchema']['additionalProperties'], $write);
            self::assertContains('claim_id', $tools[$write]['inputSchema']['required'], $write);
        }
        foreach (['mercadolivre_refund_claim', 'mercadolivre_partial_refund_claim', 'mercadolivre_add_claim_shipping_evidence', 'mercadolivre_review_claim_return'] as $irreversible) {
            self::assertContains('confirm', $tools[$irreversible]['inputSchema']['required'], $irreversible);
            self::assertTrue($tools[$irreversible]['inputSchema']['properties']['confirm']['const']);
        }

        $this->assertOk($this->call($service, 'mercadolivre_list_claims', ['company_id' => 7, 'status' => 'opened', 'stage' => 'claim', 'order_id' => '2000008026430162']));
        self::assertSame(['listClaims', [7, 'opened', null, 'claim', '2000008026430162', null, 30, 0]], $provider->calls[0]);
        foreach (array_slice($reads, 1) as $i => $read) {
            $this->assertOk($this->call($service, $read, ['company_id' => 7, 'claim_id' => '5204934310']));
            self::assertSame([7, '5204934310'], $provider->calls[$i + 1][1]);
        }
        $n = count($provider->calls);
        $this->assertOk($this->call($service, 'mercadolivre_send_claim_message', ['company_id' => 7, 'claim_id' => '5204934310', 'receiver_role' => 'complainant', 'text' => '  Vamos resolver.  ']));
        self::assertSame(['sendClaimMessage', [7, '5204934310', 'complainant', 'Vamos resolver.']], $provider->calls[$n]);
        $this->assertOk($this->call($service, 'mercadolivre_open_claim_dispute', ['company_id' => 7, 'claim_id' => '5204934310']));
        self::assertSame(['openClaimDispute', [7, '5204934310']], $provider->calls[$n + 1]);
        $this->assertOk($this->call($service, 'mercadolivre_refund_claim', ['company_id' => 7, 'claim_id' => '5204934310', 'confirm' => true]));
        self::assertSame(['refundClaim', [7, '5204934310', true]], $provider->calls[$n + 2]);
        $this->assertOk($this->call($service, 'mercadolivre_partial_refund_claim', ['company_id' => 7, 'claim_id' => '5204934310', 'percentage' => 50, 'confirm' => true]));
        self::assertSame(['partialRefundClaim', [7, '5204934310', 50.0, true]], $provider->calls[$n + 3]);
        $this->assertOk($this->call($service, 'mercadolivre_allow_claim_return', ['company_id' => 7, 'claim_id' => '5204934310']));
        self::assertSame(['allowClaimReturn', [7, '5204934310']], $provider->calls[$n + 4]);
        $this->assertOk($this->call($service, 'mercadolivre_add_claim_shipping_evidence', ['company_id' => 7, 'claim_id' => '5204934310', 'shipping_method' => 'mail', 'shipping_company_name' => 'Correios', 'date_shipped' => '2026-12-18', 'tracking_number' => 'XX1', 'confirm' => true]));
        self::assertSame(['addClaimShippingEvidence', [7, '5204934310', ['type' => 'shipping_evidence', 'attachments' => [], 'shipping_method' => 'mail', 'shipping_company_name' => 'Correios', 'date_shipped' => '2026-12-18', 'tracking_number' => 'XX1'], true]], $provider->calls[$n + 5]);
        $this->assertOk($this->call($service, 'mercadolivre_review_claim_return', ['company_id' => 7, 'claim_id' => '5204934310', 'confirm' => true]));
        self::assertSame(['reviewClaimReturn', [7, '5204934310', [], true]], $provider->calls[$n + 6]);
        $this->assertOk($this->call($service, 'mercadolivre_review_claim_return', ['company_id' => 7, 'claim_id' => '5204934310', 'reason' => 'SRF3', 'message' => 'Faltam peças', 'confirm' => true]));
        self::assertSame(['reviewClaimReturn', [7, '5204934310', ['reason' => 'SRF3', 'message' => 'Faltam peças', 'attachments' => []], true]], $provider->calls[$n + 7]);

        $calls = count($provider->calls);
        $this->assertToolError($this->call($service, 'mercadolivre_list_claims', ['company_id' => 7, 'status' => 'pending']), 'status');
        $this->assertToolError($this->call($service, 'mercadolivre_list_claims', ['company_id' => 7, 'order_id' => '1', 'pack_id' => '2']), 'order_id');
        $this->assertToolError($this->call($service, 'mercadolivre_list_claims', ['company_id' => 7, 'limit' => 101]), 'limit');
        $this->assertToolError($this->call($service, 'mercadolivre_get_claim', ['company_id' => 7, 'claim_id' => '1;2']), 'claim_id');
        $this->assertToolError($this->call($service, 'mercadolivre_send_claim_message', ['company_id' => 7, 'claim_id' => '1', 'receiver_role' => 'respondent', 'text' => 'x']), 'receiver_role');
        $this->assertToolError($this->call($service, 'mercadolivre_send_claim_message', ['company_id' => 7, 'claim_id' => '1', 'receiver_role' => 'mediator', 'text' => str_repeat('a', 2001)]), 'text');
        $this->assertToolError($this->call($service, 'mercadolivre_refund_claim', ['company_id' => 7, 'claim_id' => '1']), 'confirm');
        $this->assertToolError($this->call($service, 'mercadolivre_refund_claim', ['company_id' => 7, 'claim_id' => '1', 'confirm' => 'true']), 'confirm');
        $this->assertToolError($this->call($service, 'mercadolivre_partial_refund_claim', ['company_id' => 7, 'claim_id' => '1', 'percentage' => 100, 'confirm' => true]), 'percentage');
        $this->assertToolError($this->call($service, 'mercadolivre_partial_refund_claim', ['company_id' => 7, 'claim_id' => '1', 'percentage' => 50]), 'confirm');
        $this->assertToolError($this->call($service, 'mercadolivre_add_claim_shipping_evidence', ['company_id' => 7, 'claim_id' => '1', 'shipping_method' => 'pombo', 'confirm' => true]), 'shipping_method');
        $this->assertToolError($this->call($service, 'mercadolivre_add_claim_shipping_evidence', ['company_id' => 7, 'claim_id' => '1', 'shipping_method' => 'mail', 'attachments' => ['../x'], 'confirm' => true]), 'attachments');
        $this->assertToolError($this->call($service, 'mercadolivre_review_claim_return', ['company_id' => 7, 'claim_id' => '1', 'reason' => 'bad', 'message' => 'm', 'confirm' => true]), 'reason');
        $this->assertToolError($this->call($service, 'mercadolivre_review_claim_return', ['company_id' => 7, 'claim_id' => '1']), 'confirm');
        self::assertCount($calls, $provider->calls);

        $readOnly = new McpServerService(true, null, new McpBusinessTools(mercadoLivreProvider: $provider));
        $names = $this->toolsByName($readOnly);
        foreach ($reads as $read) {
            self::assertArrayHasKey($read, $names);
        }
        foreach ($writes as $write) {
            self::assertArrayNotHasKey($write, $names);
            self::assertArrayHasKey('error', $this->call($readOnly, $write, ['company_id' => 7, 'claim_id' => '1', 'receiver_role' => 'mediator', 'percentage' => 50, 'shipping_method' => 'mail', 'confirm' => true, 'text' => 'x']));
        }
        self::assertCount($calls, $provider->calls);
    }

    public function testCompetitionToolsAreReadOnlyAndRouteToTheProvider(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $tools = $this->toolsByName($service);

        foreach (['mercadolivre_get_price_to_win', 'mercadolivre_list_losing_items'] as $name) {
            self::assertArrayHasKey($name, $tools);
            self::assertNotContains($name, McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS, 'competition tools never change a price');
            self::assertFalse($tools[$name]['inputSchema']['additionalProperties']);
        }
        self::assertSame(['company_id', 'item_id'], $tools['mercadolivre_get_price_to_win']['inputSchema']['required']);
        self::assertSame(['company_id'], $tools['mercadolivre_list_losing_items']['inputSchema']['required']);
        self::assertSame('losing', $tools['mercadolivre_list_losing_items']['inputSchema']['properties']['status']['default']);

        $this->assertOk($this->call($service, 'mercadolivre_get_price_to_win', ['company_id' => 7, 'item_id' => 'MLB123']));
        $this->assertOk($this->call($service, 'mercadolivre_get_price_to_win', ['company_id' => 7, 'item_id' => 'MLB123', 'include_offers' => true]));
        $this->assertOk($this->call($service, 'mercadolivre_list_losing_items', ['company_id' => 7]));
        $this->assertOk($this->call($service, 'mercadolivre_list_losing_items', ['company_id' => 7, 'status' => 'all', 'refresh' => true, 'limit' => 20]));

        self::assertSame(['getPriceToWin', [7, 'MLB123', false]], $provider->calls[0]);
        self::assertSame([7, 'MLB123', true], $provider->calls[1][1]);
        self::assertSame(['listCompetition', [7, 'losing', false, 100]], $provider->calls[2]);
        self::assertSame([7, 'all', true, 20], $provider->calls[3][1]);
    }

    public function testCompetitionToolsAreAvailableOnAReadOnlyServer(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = new McpServerService(true, null, new McpBusinessTools(mercadoLivreProvider: $provider));

        self::assertArrayHasKey('mercadolivre_get_price_to_win', $this->toolsByName($service));
        $this->assertOk($this->call($service, 'mercadolivre_list_losing_items', ['company_id' => 7]));
    }

    public function testCompetitionToolsRejectBadArguments(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);

        $this->assertToolError($this->call($service, 'mercadolivre_get_price_to_win', ['company_id' => 7, 'item_id' => 'bad']), 'item_id');
        $this->assertToolError($this->call($service, 'mercadolivre_get_price_to_win', ['company_id' => 7, 'item_id' => 'MLB1', 'include_offers' => 'yes']), 'include_offers');
        $this->assertToolError($this->call($service, 'mercadolivre_list_losing_items', ['company_id' => 7, 'status' => 'banana']), 'status');
        $this->assertToolError($this->call($service, 'mercadolivre_list_losing_items', ['company_id' => 7, 'limit' => 0]), 'limit');
        $this->assertToolError($this->call($service, 'mercadolivre_list_losing_items', ['company_id' => 'x']), 'company_id');
        self::assertSame([], $provider->calls);
    }

    public function testPricingAutomationWriteRejectsBadArgumentsAndReadOnlyServer(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);

        $this->assertToolError($this->call($service, 'mercadolivre_set_pricing_automation', ['company_id' => 7, 'item_id' => 'MLB123', 'min_price' => 0]), 'min_price');
        $this->assertToolError($this->call($service, 'mercadolivre_set_pricing_automation', ['company_id' => 7, 'item_id' => 'MLB123', 'min_price' => '10']), 'min_price');
        $this->assertToolError($this->call($service, 'mercadolivre_set_pricing_automation', ['company_id' => 7, 'item_id' => 'MLB123', 'min_price' => 10, 'max_price' => 10]), 'max_price');
        $this->assertToolError($this->call($service, 'mercadolivre_set_pricing_automation', ['company_id' => 7, 'item_id' => 'bad', 'min_price' => 10]), 'item_id');
        self::assertSame([], $provider->calls);

        $readOnly = new McpServerService(true, null, new McpBusinessTools(mercadoLivreProvider: $provider));
        self::assertArrayHasKey('error', $this->call($readOnly, 'mercadolivre_set_pricing_automation', ['company_id' => 7, 'item_id' => 'MLB123', 'min_price' => 10]));
        self::assertSame([], $provider->calls);
    }

    public function testRemovePricingAutomationNeedsConfirmAndWriteScope(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $tools = $this->toolsByName($service);

        self::assertSame(['company_id', 'item_id', 'confirm'], $tools['mercadolivre_remove_pricing_automation']['inputSchema']['required']);
        self::assertArrayNotHasKey('mercadolivre_pause_pricing_automation', $tools);

        $this->assertToolError($this->call($service, 'mercadolivre_remove_pricing_automation', ['company_id' => 7, 'item_id' => 'MLB123', 'confirm' => false]), 'confirm');
        $this->assertToolError($this->call($service, 'mercadolivre_remove_pricing_automation', ['company_id' => 7, 'item_id' => 'MLB123', 'confirm' => 'true']), 'confirm');
        $this->assertToolError($this->call($service, 'mercadolivre_remove_pricing_automation', ['company_id' => 7, 'item_id' => 'bad', 'confirm' => true]), 'item_id');
        self::assertSame([], $provider->calls);

        $this->assertOk($this->call($service, 'mercadolivre_remove_pricing_automation', ['company_id' => 7, 'item_id' => 'MLB123', 'confirm' => true]));
        self::assertSame(['removePricingAutomation', [7, 'MLB123']], $provider->calls[0]);

        $readOnlyProvider = new RecordingMercadoLivreProvider();
        $readOnly = new McpServerService(true, null, new McpBusinessTools(mercadoLivreProvider: $readOnlyProvider));
        self::assertArrayHasKey('error', $this->call($readOnly, 'mercadolivre_remove_pricing_automation', ['company_id' => 7, 'item_id' => 'MLB123', 'confirm' => true]));
        self::assertSame([], $readOnlyProvider->calls);
    }

    public function testCreateItemDefaultsArePauseAfterCreateAndNoValidateOnly(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $item = $this->item();

        $this->assertOk($this->call($service, 'mercadolivre_create_item', ['company_id' => 7, 'item' => $item]));
        self::assertSame(['createItem', [7, $item, false, true]], $provider->calls[0]);

        $this->assertOk($this->call($service, 'mercadolivre_create_item', ['company_id' => 7, 'item' => $item, 'validate_only' => true, 'pause_after_create' => false]));
        self::assertSame([7, $item, true, false], $provider->calls[1][1]);
    }

    public function testCreateItemAcceptsFamilyNameWithoutTitleAndDropsTitle(): void
    {
        // User-product categories (MLB3843) require family_name and reject
        // title; the MCP must not demand title nor forward it (#237).
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $item = $this->item();
        unset($item['title']);
        $item['family_name'] = 'Alto-falante Cayatek IA-5255';

        $this->assertOk($this->call($service, 'mercadolivre_create_item', ['company_id' => 7, 'item' => $item, 'validate_only' => true]));
        self::assertSame($item, $provider->calls[0][1][1]);
        self::assertArrayNotHasKey('title', $provider->calls[0][1][1]);

        $withTitle = [...$item, 'title' => 'Titulo proibido nesta categoria'];
        $this->assertOk($this->call($service, 'mercadolivre_create_item', ['company_id' => 7, 'item' => $withTitle, 'validate_only' => true]));
        self::assertArrayNotHasKey('title', $provider->calls[1][1][1]);
        self::assertSame('Alto-falante Cayatek IA-5255', $provider->calls[1][1][1]['family_name']);
    }

    public function testCreateItemRejectsMissingTitleAndFamilyName(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $item = $this->item();
        unset($item['title']);

        $this->assertToolError($this->call($service, 'mercadolivre_create_item', ['company_id' => 7, 'item' => $item]), 'item.title is required');
        $this->assertToolError($this->call($service, 'mercadolivre_create_item', ['company_id' => 7, 'item' => [...$item, 'family_name' => '  ']]), 'item.family_name');
        self::assertSame([], $provider->calls);
    }

    public function testCreateItemRejectsIncompletePayloads(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $missingPrice = $this->item();
        unset($missingPrice['price']);

        $this->assertToolError($this->call($service, 'mercadolivre_create_item', ['company_id' => 7, 'item' => $missingPrice]), 'item.price is required');
        $this->assertToolError($this->call($service, 'mercadolivre_create_item', ['company_id' => 7, 'item' => [...$this->item(), 'description' => 'x']]), 'mercadolivre_update_item_description');
        $this->assertToolError($this->call($service, 'mercadolivre_create_item', ['company_id' => 7, 'item' => $this->item(), 'validate_only' => 'yes']), 'booleans');
        self::assertSame([], $provider->calls);
    }

    public function testUpdateItemSendsOnlyWhitelistedFields(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);

        $this->assertOk($this->call($service, 'mercadolivre_update_item', ['company_id' => 7, 'item_id' => 'MLB123', 'fields' => ['price' => 280, 'available_quantity' => 3]]));
        self::assertSame(['updateItem', [7, 'MLB123', ['price' => 280, 'available_quantity' => 3]]], $provider->calls[0]);

        $this->assertToolError($this->call($service, 'mercadolivre_update_item', ['company_id' => 7, 'item_id' => 'MLB123', 'fields' => ['status' => 'paused']]), 'mercadolivre_update_item_status');
        $this->assertToolError($this->call($service, 'mercadolivre_update_item', ['company_id' => 7, 'item_id' => 'MLB123', 'fields' => ['seller_id' => 1]]), 'Unsupported fields: seller_id');
        $this->assertToolError($this->call($service, 'mercadolivre_update_item', ['company_id' => 7, 'item_id' => 'MLB123', 'fields' => ['price' => -1]]), 'price');
        $this->assertToolError($this->call($service, 'mercadolivre_update_item', ['company_id' => 7, 'item_id' => '../users/me', 'fields' => ['price' => 1]]), 'item_id');
        $this->assertToolError($this->call($service, 'mercadolivre_update_item', ['company_id' => 7, 'item_id' => 'MLB123', 'fields' => []]), 'fields');
        self::assertCount(1, $provider->calls);
    }

    public function testDescriptionStatusAndSync(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);

        $this->assertOk($this->call($service, 'mercadolivre_update_item_description', ['company_id' => 7, 'item_id' => 'MLB123', 'plain_text' => 'Texto']));
        $this->assertOk($this->call($service, 'mercadolivre_update_item_status', ['company_id' => 7, 'item_id' => 'MLB123', 'status' => 'paused']));
        $this->assertToolError($this->call($service, 'mercadolivre_update_item_status', ['company_id' => 7, 'item_id' => 'MLB123', 'status' => 'closed']), 'confirm_close');
        $this->assertOk($this->call($service, 'mercadolivre_update_item_status', ['company_id' => 7, 'item_id' => 'MLB123', 'status' => 'closed', 'confirm_close' => true]));
        $this->assertOk($this->call($service, 'mercadolivre_sync_item', ['company_id' => 7, 'item_id' => 'MLB123']));

        self::assertSame([
            ['updateItemDescription', [7, 'MLB123', 'Texto']],
            ['updateItemStatus', [7, 'MLB123', 'paused']],
            ['updateItemStatus', [7, 'MLB123', 'closed']],
            ['syncItem', [7, 'MLB123']],
        ], $provider->calls);
    }

    public function testOrderFinanceToolIsReadOnlyAndCallsTheProvider(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $tools = $this->toolsByName($service);

        self::assertArrayHasKey('mercadolivre_get_order_finance', $tools);
        self::assertSame(['company_id', 'order_id'], $tools['mercadolivre_get_order_finance']['inputSchema']['required']);
        self::assertNotContains('mercadolivre_get_order_finance', McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS);

        $this->assertOk($this->call($service, 'mercadolivre_get_order_finance', ['company_id' => 7, 'order_id' => '2000099']));
        self::assertSame([['getOrderFinance', [7, '2000099']]], $provider->calls);
    }

    public function testClipToolsReadUploadAndValidation(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider);
        $tools = $this->toolsByName($service);
        self::assertArrayHasKey('mercadolivre_get_item_clips', $tools);
        self::assertSame(['company_id', 'item_id', 'filename', 'video_base64'], $tools['mercadolivre_upload_item_clip']['inputSchema']['required']);

        $video = "\x00\x00\x00\x18ftypmp42" . str_repeat("\x00", 32);
        $this->assertOk($this->call($service, 'mercadolivre_get_item_clips', ['company_id' => 7, 'item_id' => 'MLB123']));
        $this->assertOk($this->call($service, 'mercadolivre_upload_item_clip', [
            'company_id' => 7, 'item_id' => 'MLB123', 'filename' => 'clip.mp4',
            'video_base64' => base64_encode($video),
        ]));
        self::assertSame([
            ['getItemClips', [7, 'MLB123']],
            ['uploadItemClip', [7, 'MLB123', 'clip.mp4', $video, null]],
        ], $provider->calls);

        $this->assertToolError($this->call($service, 'mercadolivre_upload_item_clip', [
            'company_id' => 7, 'item_id' => 'MLB123', 'filename' => 'clip.txt', 'video_base64' => base64_encode($video),
        ]), 'filename');
        $this->assertToolError($this->call($service, 'mercadolivre_upload_item_clip', [
            'company_id' => 7, 'item_id' => 'MLB123', 'filename' => 'clip.mp4', 'video_base64' => '!!!not-base64!!!',
        ]), 'base64');
        $this->assertToolError($this->call($service, 'mercadolivre_upload_item_clip', [
            'company_id' => 7, 'item_id' => 'MLB123', 'filename' => 'clip.mp4',
            'video_base64' => base64_encode(str_repeat('x', McpBusinessTools::MERCADOLIVRE_CLIP_MAX_BYTES + 1)),
        ]), 'MB MCP upload limit');
        self::assertCount(2, $provider->calls);
    }

    public function testOauthTokenWithoutWriteScopeGetsToolErrorAndSessionStaysUsable(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider, $this->oauthRequest('mcp:read'));

        foreach ([...McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS, 'write_business_data'] as $write) {
            $response = $this->call($service, $write, ['company_id' => 7, 'item_id' => 'MLB123', 'item' => $this->item(), 'operation' => 'create_product', 'payload' => ['product' => 'x']]);
            self::assertArrayNotHasKey('error', $response, $write . ' must not be a JSON-RPC error');
            self::assertTrue($response['result']['isError'], $write);
            self::assertStringContainsString('mcp:write', $response['result']['content'][0]['text']);
        }
        self::assertSame([], $provider->calls);

        // Reads keep working on the same connection.
        $this->assertOk($this->call($service, 'mercadolivre_get_item', ['company_id' => 7, 'item_id' => 'MLB123']));
        self::assertFalse($service->discovery()['writeScopeGranted']);
    }

    public function testOauthTokenWithWriteScopeCanWrite(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider, $this->oauthRequest('mcp:read mcp:write'));

        $this->assertOk($this->call($service, 'mercadolivre_update_item_status', ['company_id' => 7, 'item_id' => 'MLB123', 'status' => 'paused']));
        self::assertTrue($service->discovery()['writeScopeGranted']);
    }

    public function testFirstPartyRequestWithoutOauthScopesKeepsExistingPolicy(): void
    {
        $provider = new RecordingMercadoLivreProvider();
        $service = $this->service($provider, Request::create('/mcp', 'POST'));

        $this->assertOk($this->call($service, 'mercadolivre_sync_item', ['company_id' => 7, 'item_id' => 'MLB123']));
    }

    public function testRegisteredProvidersReceiveWriteDisabledWithoutWriteScope(): void
    {
        $toolProvider = new class implements McpToolProviderInterface {
            public ?bool $writeEnabled = null;

            public function definitions(bool $writeEnabled): array
            {
                return [['name' => 'demo_write', 'description' => 'demo', 'inputSchema' => ['type' => 'object']]];
            }

            public function call(string $name, array $arguments, bool $writeEnabled): mixed
            {
                $this->writeEnabled = $writeEnabled;

                return ['ok' => true];
            }
        };
        $stack = new RequestStack();
        $stack->push($this->oauthRequest('mcp:read'));
        $service = new McpServerService(false, null, null, null, toolProviders: [$toolProvider], requestStack: $stack);

        $this->call($service, 'demo_write', []);

        self::assertFalse($toolProvider->writeEnabled);
    }

    public function testEveryMercadoLivreWriteToolIsInTheGlobalWriteList(): void
    {
        foreach (McpBusinessTools::MERCADOLIVRE_WRITE_TOOLS as $tool) {
            self::assertContains($tool, McpBusinessTools::writeToolNames());
        }
        $readOnlyNames = array_column(McpBusinessTools::mercadoLivreDefinitions(false), 'name');
        self::assertSame([], array_intersect($readOnlyNames, McpBusinessTools::writeToolNames()));
    }

    private function service(RecordingMercadoLivreProvider $provider, ?Request $request = null): McpServerService
    {
        $stack = new RequestStack();
        if ($request !== null) {
            $stack->push($request);
        }
        $writes = $this->createStub(McpWriteOperationProviderInterface::class);
        $writes->method('write')->willReturn(['ok' => true]);

        return new McpServerService(false, null, new McpBusinessTools(writeProvider: $writes, mercadoLivreProvider: $provider), requestStack: $stack);
    }

    private function oauthRequest(string $scopes): Request
    {
        $request = Request::create('/mcp/erp.jaguncos.com.br', 'POST');
        $request->attributes->set('oauth_scopes', $scopes);

        return $request;
    }

    /** @return array<string, mixed> */
    private function item(): array
    {
        return [
            'title' => 'Produto de teste',
            'category_id' => 'MLB1234',
            'price' => 280,
            'currency_id' => 'BRL',
            'available_quantity' => 1,
            'buying_mode' => 'buy_it_now',
            'listing_type_id' => 'gold_special',
            'condition' => 'new',
            'seller_custom_field' => 'SKU-1',
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function toolsByName(McpServerService $service): array
    {
        $tools = $service->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'];

        return array_column($tools, null, 'name');
    }

    /** @return array<string, mixed> */
    private function call(McpServerService $service, string $name, array $arguments): array
    {
        return $service->handle([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ]);
    }

    private function assertOk(array $response): void
    {
        self::assertArrayHasKey('result', $response, json_encode($response));
        self::assertFalse($response['result']['isError'], json_encode($response));
    }

    private function assertToolError(array $response, string $needle): void
    {
        self::assertArrayHasKey('error', $response, json_encode($response));
        self::assertStringContainsString($needle, $response['error']['message']);
    }
}

final class RecordingMercadoLivreProvider implements McpMercadoLivreProviderInterface
{
    /** @var list<array{0: string, 1: list<mixed>}> */
    public array $calls = [];

    public function getStatus(int $companyId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getCurrentUser(int $companyId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function searchItems(int $companyId, int $offset = 0, int $limit = 50): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getItem(int $companyId, string $itemId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getItemDescription(int $companyId, string $itemId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getCategory(int $companyId, string $categoryId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getOrder(int $companyId, string $orderId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getOrderFinance(int $companyId, string $orderId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function searchOrders(int $companyId, int $offset = 0, int $limit = 50, ?string $status = null): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function importOrders(int $companyId, int $limit = 20, ?string $status = null): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function importProducts(int $companyId, int $showcaseId, int $limit = 50): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getCategoryAttributes(int $companyId, string $categoryId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function createItem(int $companyId, array $item, bool $validateOnly = false, bool $pauseAfterCreate = true): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function updateItem(int $companyId, string $itemId, array $fields): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function updateItemDescription(int $companyId, string $itemId, string $plainText): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function updateItemStatus(int $companyId, string $itemId, string $status): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function syncItem(int $companyId, string $itemId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getPricingAutomation(int $companyId, string $itemId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getCatalogEligibility(int $companyId, array $itemIds): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function optInCatalogListing(int $companyId, string $itemId, string $catalogProductId, ?int $variationId = null): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listPromotions(int $companyId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getPromotion(int $companyId, string $promotionId, string $promotionType, bool $includeItems = true, ?string $status = null, ?string $itemId = null, int $limit = 50, ?string $searchAfter = null): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getItemPromotions(int $companyId, string $itemId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function joinPromotion(int $companyId, string $itemId, array $input): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function leavePromotion(int $companyId, string $itemId, string $promotionType, ?string $promotionId = null): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function createSellerCampaign(int $companyId, string $name, string $startDate, string $finishDate): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listAdsAdvertisers(int $companyId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listAdsCampaigns(int $companyId, ?string $advertiserId = null, ?string $status = null, ?string $dateFrom = null, ?string $dateTo = null, ?array $metrics = null, int $limit = 50, int $offset = 0, bool $summary = false): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getAdsCampaign(int $companyId, string $campaignId, ?string $advertiserId = null, ?string $dateFrom = null, ?string $dateTo = null, ?array $metrics = null): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listAdsCampaignAds(int $companyId, string $campaignId, ?string $advertiserId = null, ?string $dateFrom = null, ?string $dateTo = null, ?array $metrics = null, ?string $status = null, int $limit = 50, int $offset = 0): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function updateAdsCampaign(int $companyId, string $campaignId, ?string $status = null, ?float $budget = null, ?string $advertiserId = null): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getFullStock(int $companyId, ?string $itemId = null, ?string $inventoryIds = null, bool $conditions = true): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listFullOperations(int $companyId, string $inventoryId, ?string $dateFrom = null, ?string $dateTo = null, ?string $type = null, int $limit = 100, ?string $scroll = null): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getFullOperation(int $companyId, string $operationId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getFullReplenishment(int $companyId, ?string $userProductId = null, string $country = 'BR', ?string $shippingUrgency = null, ?string $productTags = null, int $limit = 20, int $offset = 0): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getFullReport(int $companyId, string $country = 'BR', ?string $shippingUrgency = null, ?string $productTags = null, int $limit = 20, int $offset = 0): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getFullStockAge(int $companyId, string $inventoryId, ?array $rates = null): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function syncFullReplenishment(int $companyId, string $country = 'BR'): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listQuestions(int $companyId, ?string $status = null, ?string $itemId = null, ?string $fromUserId = null, int $limit = 50, int $offset = 0, string $sort = 'DESC'): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getQuestion(int $companyId, string $questionId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function answerQuestion(int $companyId, string $questionId, string $text): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listQuestionBlocklist(int $companyId, int $limit = 50, int $offset = 0): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function blockQuestionBuyer(int $companyId, string $buyerId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function unblockQuestionBuyer(int $companyId, string $buyerId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listUnreadMessages(int $companyId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getPackMessages(int $companyId, string $packId, int $limit = 50, int $offset = 0): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function sendPackMessage(int $companyId, string $packId, string $text): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getOrderPayments(int $companyId, string $orderId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getOrderDiscounts(int $companyId, string $orderId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getOrderShipments(int $companyId, string $orderId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getOrderFeedback(int $companyId, string $orderId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getPack(int $companyId, string $packId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listPackNotes(int $companyId, string $packId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function addPackNote(int $companyId, string $packId, string $note): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getShipment(int $companyId, string $shipmentId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getShipmentLabel(int $companyId, string $shipmentId, string $responseType = 'pdf'): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listPendingShipments(int $companyId, bool $refresh = false): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function sendOrderFeedback(int $companyId, string $orderId, bool $fulfilled, string $rating, ?string $message, ?string $reason, ?bool $restockItem, bool $confirm): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function replyOrderFeedback(int $companyId, string $orderId, string $reply): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listBillingPeriods(int $companyId, int $limit = 12, int $offset = 0): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getBillingPayments(int $companyId, string $periodKey, int $limit = 50, int $offset = 0): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getBillingPaymentCharges(int $companyId, string $paymentId, int $limit = 100, int $offset = 0): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getListingsBatch(int $companyId, array $itemIds, array $include = []): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getListingVariations(int $companyId, string $itemId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getListingPictures(int $companyId, string $itemId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getListingAttributes(int $companyId, string $itemId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getListingQuality(int $companyId, string $itemId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getListingInfractions(int $companyId, ?string $itemId = null, ?string $since = null, ?string $until = null, int $limit = 20, int $offset = 0): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getListingModeration(int $companyId, string $itemId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getListingTypes(int $companyId, string $itemId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getListingVisits(int $companyId, string $itemId, int $last = 30, ?string $ending = null): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function addListingPicture(int $companyId, string $itemId, ?string $source = null, ?string $pictureId = null): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function removeListingPicture(int $companyId, string $itemId, string $pictureId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function reorderListingPictures(int $companyId, string $itemId, array $pictureIds): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function addListingVariation(int $companyId, string $itemId, array $variation): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function updateListingVariation(int $companyId, string $itemId, string $variationId, array $changes, bool $confirm = false): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function removeListingVariation(int $companyId, string $itemId, string $variationId, bool $confirm = false): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function setListingAttributes(int $companyId, string $itemId, array $attributes, bool $confirm = false): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function changeListingType(int $companyId, string $itemId, string $listingTypeId, bool $confirm = false): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getNotificationTopics(int $companyId, int $days = 7): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listNotifications(int $companyId, ?string $topic = null, ?string $status = null, bool $attentionOnly = false, ?string $since = null, int $limit = 30, int $offset = 0): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getNotification(int $companyId, string $eventId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function retryNotification(int $companyId, string $eventId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getMissedFeeds(int $companyId, ?string $topic = null, int $limit = 50, int $offset = 0): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function reprocessMissedFeeds(int $companyId, ?string $topic = null): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listClaims(int $companyId, ?string $status = null, ?string $type = null, ?string $stage = null, ?string $orderId = null, ?string $packId = null, int $limit = 30, int $offset = 0): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getClaim(int $companyId, string $claimId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getClaimMessages(int $companyId, string $claimId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getClaimEvidences(int $companyId, string $claimId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getClaimHistory(int $companyId, string $claimId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getClaimResolutions(int $companyId, string $claimId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getClaimReturn(int $companyId, string $claimId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listReturnReasons(int $companyId, string $claimId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function sendClaimMessage(int $companyId, string $claimId, string $receiverRole, string $text): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function openClaimDispute(int $companyId, string $claimId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function refundClaim(int $companyId, string $claimId, bool $confirm): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function partialRefundClaim(int $companyId, string $claimId, float $percentage, bool $confirm): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function allowClaimReturn(int $companyId, string $claimId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function addClaimShippingEvidence(int $companyId, string $claimId, array $evidence, bool $confirm): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function reviewClaimReturn(int $companyId, string $claimId, array $review, bool $confirm): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function setPricingAutomation(int $companyId, string $itemId, float $minPrice, ?float $maxPrice = null, ?string $ruleId = null): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function removePricingAutomation(int $companyId, string $itemId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getPriceToWin(int $companyId, string $itemId, bool $withOffers = false): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listCompetition(int $companyId, ?string $status = 'losing', bool $refresh = false, int $limit = 100): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getItemClips(int $companyId, string $itemId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function uploadItemClip(int $companyId, string $itemId, string $filename, string $content, ?string $siteId = null): array { return $this->record(__FUNCTION__, func_get_args()); }

    private function record(string $method, array $args): array
    {
        $this->calls[] = [$method, $args];

        return ['ok' => true];
    }
}
