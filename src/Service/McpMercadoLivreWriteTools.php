<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * Mercado Livre write tools (api-platform-mcp#230): order/product import and
 * listing create, update, description, status, stock sync and clip upload.
 * Schemas and argument validation live here; McpBusinessTools composes the
 * trait and provides the shared Mercado Livre helpers (provider, company id,
 * item id, MERCADOLIVRE_WRITE_TOOLS). Every tool here requires the mcp:write
 * scope over OAuth.
 */
trait McpMercadoLivreWriteTools
{
    /** Decoded clip size cap for the base64 MCP transport (Mercado Livre allows 280 MB via its API). */
    public const MERCADOLIVRE_CLIP_MAX_BYTES = 16 * 1024 * 1024;
    /** Listing fields mercadolivre_update_item may send (status/description have their own tools). */
    public const MERCADOLIVRE_UPDATABLE_FIELDS = [
        'title', 'price', 'available_quantity', 'pictures', 'attributes', 'variations',
        'shipping', 'sale_terms', 'video_id', 'condition', 'seller_custom_field',
    ];

    /**
     * @param array<string, array<string, mixed>> $company company_id schema
     * @return list<array<string, mixed>>
     */
    private static function mercadoLivreWriteDefinitions(array $company): array
    {
        $definitions = [];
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

        return $definitions;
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
}
