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

    /** Pricing automation (min/max price) and available rules of a listing: GET /pricing-automation/items/{id}/automation + /rules. */
    public function getPricingAutomation(int $companyId, string $itemId): array;

    /**
     * Sets min/max price of the listing automation (PUT, or POST when it has none yet). Must report before/after and
     * log the change; $maxPrice null keeps the current maximum; $ruleId null picks the current/best rule.
     */
    public function setPricingAutomation(int $companyId, string $itemId, float $minPrice, ?float $maxPrice = null, ?string $ruleId = null): array;

    /** Removes the listing automation (DELETE /pricing-automation/items/{id}/automation), reporting before/after and logging it. */
    public function removePricingAutomation(int $companyId, string $itemId): array;

    /**
     * Competition of a catalog listing: GET /items/{id}/price_to_win (status winning | competing | sharing_first_place,
     * price to win, best competitor, opportunity conditions) and, with $withOffers, the offers of the catalog product.
     * A listing outside the catalog or without data is status no_data, never winning. Read-only (api-platform-integration#413).
     */
    public function getPriceToWin(int $companyId, string $itemId, bool $withOffers = false): array;

    /**
     * Stored competition readings of the company: counts per status and the listings of $status (losing = competing,
     * sharing_first_place, winning, no_data, all), losing ones first by the biggest gap to win. With $refresh it first
     * reads the listings with the oldest reading. Read-only (api-platform-integration#413).
     */
    public function listCompetition(int $companyId, ?string $status = 'losing', bool $refresh = false, int $limit = 100): array;

    /**
     * Catalog eligibility of 1 to 20 listings: GET /items/{id}/catalog_listing_eligibility or
     * /multiget/catalog_listing_eligibility (status READY_FOR_OPTIN, ALREADY_OPTED_IN, COMPETING, ..., per variation).
     * Read-only (api-platform-integration#428).
     *
     * @param list<string> $itemIds
     */
    public function getCatalogEligibility(int $companyId, array $itemIds): array;

    /**
     * Opt-in of a traditional listing (or one variation) into a catalog product: POST /items/catalog_listings. Only
     * sent when the eligibility just read is READY_FOR_OPTIN; answers before/after and logs the change
     * (api-platform-integration#428).
     */
    public function optInCatalogListing(int $companyId, string $itemId, string $catalogProductId, ?int $variationId = null): array;

    /** Promotions and campaigns of the seller: GET /seller-promotions/users/{user_id} (api-platform-integration#429). */
    public function listPromotions(int $companyId): array;

    /** One promotion and, optionally, its items (status=candidate = eligible): GET /seller-promotions/promotions/{id}[/items]. */
    public function getPromotion(int $companyId, string $promotionId, string $promotionType, bool $includeItems = true, ?string $status = null, ?string $itemId = null, int $limit = 50, ?string $searchAfter = null): array;

    /** Promotions of a listing with reference price and credibility range: GET /seller-promotions/items/{item}. */
    public function getItemPromotions(int $companyId, string $itemId): array;

    /**
     * Joins a promotion by price (DEAL, SELLER_CAMPAIGN, PRICE_DISCOUNT); validated, answers before/after and logs.
     *
     * @param array<string, mixed> $input promotion_type, promotion_id, deal_price, top_deal_price, start_date, finish_date
     */
    public function joinPromotion(int $companyId, string $itemId, array $input): array;

    /** Leaves one promotion; answers before/after and logs. */
    public function leavePromotion(int $companyId, string $itemId, string $promotionType, ?string $promotionId = null): array;

    /** Manual SELLER_CAMPAIGN (exception); answers the campaign and logs. */
    public function createSellerCampaign(int $companyId, string $name, string $startDate, string $finishDate): array;

    /** Product Ads advertisers of the account: GET /advertising/advertisers?product_id=PADS (api-platform-integration#430). */
    public function listAdsAdvertisers(int $companyId): array;

    /**
     * Product Ads campaigns with spend/ROAS metrics for the period (last 90 days).
     *
     * @param list<string>|null $metrics
     */
    public function listAdsCampaigns(int $companyId, ?string $advertiserId = null, ?string $status = null, ?string $dateFrom = null, ?string $dateTo = null, ?array $metrics = null, int $limit = 50, int $offset = 0, bool $summary = false): array;

    /** @param list<string>|null $metrics */
    public function getAdsCampaign(int $companyId, string $campaignId, ?string $advertiserId = null, ?string $dateFrom = null, ?string $dateTo = null, ?array $metrics = null): array;

    /** Ads (ad groups) of a campaign with metrics. @param list<string>|null $metrics */
    public function listAdsCampaignAds(int $companyId, string $campaignId, ?string $advertiserId = null, ?string $dateFrom = null, ?string $dateTo = null, ?array $metrics = null, ?string $status = null, int $limit = 50, int $offset = 0): array;

    /** Pauses/activates and/or changes the daily budget of a campaign; validated, answers before/after and logs. */
    public function updateAdsCampaign(int $companyId, string $campaignId, ?string $status = null, ?float $budget = null, ?string $advertiserId = null): array;

    /** Full stock by inventory_id or listing: GET /inventories/{id}/stock/fulfillment (api-platform-integration#431). Read-only. */
    public function getFullStock(int $companyId, ?string $itemId = null, ?string $inventoryIds = null, bool $conditions = true): array;

    /** Full stock operations of an inventory_id (60 days per query, 12 months back). Read-only. */
    public function listFullOperations(int $companyId, string $inventoryId, ?string $dateFrom = null, ?string $dateTo = null, ?string $type = null, int $limit = 100, ?string $scroll = null): array;

    public function getFullOperation(int $companyId, string $operationId): array;

    /** Replenishment planning of one User Product, or (without it) a page of the seller's products. Read-only. */
    public function getFullReplenishment(int $companyId, ?string $userProductId = null, string $country = 'BR', ?string $shippingUrgency = null, ?string $productTags = null, int $limit = 20, int $offset = 0): array;

    /** Planning + Full stock per product with totals. Read-only. */
    public function getFullReport(int $companyId, string $country = 'BR', ?string $shippingUrgency = null, ?string $productTags = null, int $limit = 20, int $offset = 0): array;

    /** ESTIMATED stock age by band (FIFO over the operations) and cost estimate with the rates informed. Read-only. @param array<string, int|float>|null $rates */
    public function getFullStockAge(int $companyId, string $inventoryId, ?array $rates = null): array;

    /** Manual run of the Full replenishment sync into the ERP; answers before/after and logs. */
    public function syncFullReplenishment(int $companyId, string $country = 'BR'): array;

    /** Pre-sale questions received by the seller (api-platform-integration#432). Read-only; buyer contact data is not returned. */
    public function listQuestions(int $companyId, ?string $status = null, ?string $itemId = null, ?string $fromUserId = null, int $limit = 50, int $offset = 0, string $sort = 'DESC'): array;

    public function getQuestion(int $companyId, string $questionId): array;

    /** Answers an UNANSWERED question (up to 2000 characters); validated, answers before/after and logs. */
    public function answerQuestion(int $companyId, string $questionId, string $text): array;

    public function listQuestionBlocklist(int $companyId, int $limit = 50, int $offset = 0): array;

    /** Blocks a buyer from asking questions; validated, answers before/after and logs. */
    public function blockQuestionBuyer(int $companyId, string $buyerId): array;

    public function unblockQuestionBuyer(int $companyId, string $buyerId): array;

    /** Post-sale conversations with unread buyer messages. Read-only. */
    public function listUnreadMessages(int $companyId): array;

    /** Post-sale messages of a pack/order, without marking them as read. Read-only. */
    public function getPackMessages(int $companyId, string $packId, int $limit = 50, int $offset = 0): array;

    /** Answers the buyer of a pack (350 characters); the seller never starts a conversation; answers before/after and logs. */
    public function sendPackMessage(int $companyId, string $packId, string $text): array;

    /** Claims (reclamações) of the seller as respondent; buyer personal data is not returned (api-platform-integration#433). */
    public function listClaims(int $companyId, ?string $status = null, ?string $type = null, ?string $stage = null, ?string $orderId = null, ?string $packId = null, int $limit = 30, int $offset = 0): array;

    /** Claim + detail + the seller available actions + reputation impact. */
    public function getClaim(int $companyId, string $claimId): array;

    public function getClaimMessages(int $companyId, string $claimId): array;

    public function getClaimEvidences(int $companyId, string $claimId): array;

    public function getClaimHistory(int $companyId, string $claimId): array;

    /** Expected resolutions and the partial refund offers. */
    public function getClaimResolutions(int $companyId, string $claimId): array;

    /** The return linked to the claim, its reviews and cost. */
    public function getClaimReturn(int $companyId, string $claimId): array;

    public function listReturnReasons(int $companyId, string $claimId): array;

    /** Message to the complainant or the mediator; only with the matching available action; answers before/after and logs. */
    public function sendClaimMessage(int $companyId, string $claimId, string $receiverRole, string $text): array;

    public function openClaimDispute(int $companyId, string $claimId): array;

    /** Full refund; $confirm must be true. */
    public function refundClaim(int $companyId, string $claimId, bool $confirm): array;

    /** Partial refund among the offered percentages; $confirm must be true. */
    public function partialRefundClaim(int $companyId, string $claimId, float $percentage, bool $confirm): array;

    public function allowClaimReturn(int $companyId, string $claimId): array;

    /** Proof of shipping or shipping promise; $confirm must be true. @param array<string, mixed> $evidence */
    public function addClaimShippingEvidence(int $companyId, string $claimId, array $evidence, bool $confirm): array;

    /** Return review (empty = OK; reason + message = failed); $confirm must be true. @param array<string, mixed> $review */
    public function reviewClaimReturn(int $companyId, string $claimId, array $review, bool $confirm): array;

    /** Payments of an order (amounts, fees, method) with totals; no buyer or card data. */
    public function getOrderPayments(int $companyId, string $orderId): array;

    public function getOrderDiscounts(int $companyId, string $orderId): array;

    public function getOrderShipments(int $companyId, string $orderId): array;

    public function getOrderFeedback(int $companyId, string $orderId): array;

    public function getPack(int $companyId, string $packId): array;

    public function listPackNotes(int $companyId, string $packId): array;

    /** Private note on a pack; answers before/after. */
    public function addPackNote(int $companyId, string $packId, string $note): array;

    /** Shipment of the seller (status, tracking, costs, destination city/state). */
    public function getShipment(int $companyId, string $shipmentId): array;

    /** Label (pdf|zpl2) of one shipment; ML marks it printed, so it answers before/after. */
    public function getShipmentLabel(int $companyId, string $shipmentId, string $responseType = 'pdf'): array;

    /** Shipments that still leave from the seller (label routine of the packing display). */
    public function listPendingShipments(int $companyId, bool $refresh = false): array;

    /** Seller feedback of a sale (once only); $confirm must be true. */
    public function sendOrderFeedback(int $companyId, string $orderId, bool $fulfilled, string $rating, ?string $message, ?string $reason, ?bool $restockItem, bool $confirm): array;

    public function replyOrderFeedback(int $companyId, string $orderId, string $reply): array;

    public function listBillingPeriods(int $companyId, int $limit = 12, int $offset = 0): array;

    public function getBillingPayments(int $companyId, string $periodKey, int $limit = 50, int $offset = 0): array;

    public function getBillingPaymentCharges(int $companyId, string $paymentId, int $limit = 100, int $offset = 0): array;

    /** Clips of a listing with moderation status per site (GET /marketplace/items/{id}/clips). */
    public function getItemClips(int $companyId, string $itemId): array;

    /**
     * Uploads a clip (short vertical video, MP4/MOV/MPEG/AVI) to an active
     * listing (POST /marketplace/items/{id}/clips/upload). $content is the
     * raw file bytes; the clip enters Mercado Livre moderation (24-48h).
     */
    public function uploadItemClip(int $companyId, string $itemId, string $filename, string $content, ?string $siteId = null): array;

    /** Up to 20 listings in one call; $include: quality, visits (api-platform-integration#435). */
    public function getListingsBatch(int $companyId, array $itemIds, array $include = []): array;

    public function getListingVariations(int $companyId, string $itemId): array;

    public function getListingPictures(int $companyId, string $itemId): array;

    public function getListingAttributes(int $companyId, string $itemId): array;

    /** GET /item/{id}/performance. */
    public function getListingQuality(int $companyId, string $itemId): array;

    public function getListingInfractions(int $companyId, ?string $itemId = null, ?string $since = null, ?string $until = null, int $limit = 20, int $offset = 0): array;

    public function getListingModeration(int $companyId, string $itemId): array;

    public function getListingTypes(int $companyId, string $itemId): array;

    public function getListingVisits(int $companyId, string $itemId, int $last = 30, ?string $ending = null): array;

    /** One of $source (public URL) or $pictureId; answers before/after. */
    public function addListingPicture(int $companyId, string $itemId, ?string $source = null, ?string $pictureId = null): array;

    /** Never the last picture nor one used by a variation. */
    public function removeListingPicture(int $companyId, string $itemId, string $pictureId): array;

    /** $pictureIds must be exactly the current pictures. */
    public function reorderListingPictures(int $companyId, string $itemId, array $pictureIds): array;

    public function addListingVariation(int $companyId, string $itemId, array $variation): array;

    /** $changes: price, available_quantity, picture_ids, seller_custom_field; price jump above 50% needs $confirm. */
    public function updateListingVariation(int $companyId, string $itemId, string $variationId, array $changes, bool $confirm = false): array;

    /** Never the last variation; with stock or sales needs $confirm. */
    public function removeListingVariation(int $companyId, string $itemId, string $variationId, bool $confirm = false): array;

    public function setListingAttributes(int $companyId, string $itemId, array $attributes, bool $confirm = false): array;

    /** Only to a type Mercado Livre allows; needs $confirm. */
    public function changeListingType(int $companyId, string $itemId, string $listingTypeId, bool $confirm = false): array;

    /** Topics of the notifications (webhooks) the integration understands, how each is handled and the counts of the last days. */
    public function getNotificationTopics(int $companyId, int $days = 7): array;

    /** Events received (queued|processing|processed|error|pending), newest first; $attentionOnly = only the ones asking for the seller. */
    public function listNotifications(int $companyId, ?string $topic = null, ?string $status = null, bool $attentionOnly = false, ?string $since = null, int $limit = 30, int $offset = 0): array;

    public function getNotification(int $companyId, string $eventId): array;

    /** Puts a failed event back in the queue; answers before/after. */
    public function retryNotification(int $companyId, string $eventId): array;

    /** What Mercado Livre could not deliver (kept 2 days). Read-only. */
    public function getMissedFeeds(int $companyId, ?string $topic = null, int $limit = 50, int $offset = 0): array;

    /** Passes the missed notifications through the same queue as the webhook (idempotent). */
    public function reprocessMissedFeeds(int $companyId, ?string $topic = null): array;
}
