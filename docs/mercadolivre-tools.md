# Mercado Livre MCP tools (api-platform-mcp#230)

Implemented by `ControleOnline\Service\Mcp\MercadoLivreMcpProvider` in api-platform-integration, reusing the company's existing Mercado Livre connection (no parallel Mercado Livre app). Every tool takes `company_id`; the provider re-checks that the user can access that company and that Mercado Livre is connected. Mercado Livre errors come back with code/message only (no token).

## Read
`mercadolivre_status`, `mercadolivre_get_current_user`, `mercadolivre_search_items`, `mercadolivre_get_item`, `mercadolivre_get_item_description`, `mercadolivre_get_category`, `mercadolivre_get_category_attributes`, `mercadolivre_get_order`, `mercadolivre_get_order_finance` (financeiro do pedido: invoices vinculadas, custo por produto e lucro por item/pedido; api-platform-integration#407), `mercadolivre_search_orders`, `mercadolivre_get_item_clips` (clips + moderation status per site), `mercadolivre_get_pricing_automation` (regra, preço mínimo/máximo da automação de preços e regras disponíveis do anúncio; api-platform-integration#427), `mercadolivre_get_price_to_win` (concorrência de um anúncio de catálogo ao vivo: status winning/competing/sharing_first_place ou no_data, preço para ganhar, melhor concorrente, condições de oportunidade e, com `include_offers`, as ofertas do catálogo) e `mercadolivre_list_losing_items` (anúncios da empresa por status, por padrão os que estão PERDENDO, maior diferença primeiro, com nosso preço, preço para ganhar, mínimo configurado e data da leitura; `refresh=true` lê antes os de leitura mais antiga). Ambas só leem: nenhuma altera preço; anúncio fora do catálogo ou sem leitura é `no_data`, nunca "ganhando" (api-platform-integration#413).

## Write (need `mcp:write` over OAuth)
| Tool | Behaviour |
| --- | --- |
| `mercadolivre_create_item` | `item` = full POST /items payload. `validate_only` (default **false**) only calls `/items/validate`. `pause_after_create` (default **true**) pauses the listing right after creation and reports the final status. A `seller_custom_field` (SKU) that already exists in a listing of the seller is refused and the existing item id is returned: never duplicates. Description goes through `mercadolivre_update_item_description`. User-product categories (e.g. `MLB3843`) require `family_name` instead of `title` and reject `title`: send `family_name` (title is dropped before sending when family_name is present). |
| `mercadolivre_update_item` | `item_id` + `fields` (only: title, price, available_quantity, pictures, attributes, variations, shipping, sale_terms, video_id, condition, seller_custom_field). |
| `mercadolivre_update_item_description` | `plain_text` replaces the description. |
| `mercadolivre_update_item_status` | `active` / `paused` / `closed`; `closed` is permanent on Mercado Livre and needs `confirm_close=true`. |
| `mercadolivre_sync_item` | Pushes stock of the local product linked to the listing (existing integration sync). Not linked = clear error. |
| `mercadolivre_upload_item_clip` | `item_id` (must be active) + `filename` (.mp4/.mov/.mpeg/.avi) + `video_base64` (max 16 MB decoded over MCP) + optional `site_id` (defaults to the item prefix, e.g. MLB). Video must be vertical, 10-61s, min 360x640, with audio. Enters Mercado Livre moderation (24-48h); verify with `mercadolivre_get_item_clips`. A 403 PolicyAgent means the Clips API is not enabled for this app/listing: upload in the seller panel (Marketing > Clips) instead. |
| `mercadolivre_set_pricing_automation` | `item_id` + `min_price` (>0) + optional `max_price` (> min; omitted keeps the current maximum) + optional `rule_id` (INT/INT_EXT). Updates the automation (PUT) or creates it (POST); sends nothing when the range already matches; answers with `before`/`after` and logs the change. Read first with `mercadolivre_get_pricing_automation`. |
| `mercadolivre_import_orders`, `mercadolivre_import_products` | Unchanged; now also gated by `mcp:write`. |

## Write scope gate
`McpServerService` reads the request attribute `oauth_scopes` (set by api-platform-users for OAuth bearer requests). Without `mcp:write`, any write tool (`McpBusinessTools::writeToolNames()`, plus provider tools through `$writeEnabled=false`) returns a tool result with `isError: true` and a message asking to reconnect granting write access. It is not a JSON-RPC/HTTP error, so the session stays connected and read tools keep working. First-party session/API-key requests (no `oauth_scopes`) keep the previous policy (write provider + company permissions). `list_capabilities` exposes `writeScopeGranted`.

## Not available yet (gap)
Questions, messages (post-sale) and claims are not supported by the integration yet; no tool is exposed for them.
