# API endpoints as MCP tools (`api_list`)

Origin: [api-community#549](https://github.com/ControleOnline/api-community/issues/549).

Every API endpoint can be called through the MCP (`/mcp`) as a tool. The tools are built on every `tools/list`
from the API Platform metadata, so a new endpoint shows up without any change in the MCP.

## What becomes a tool

| Endpoint | Tool |
| --- | --- |
| REST operation described by API Platform (`Get`, `GetCollection`, `Post`, `Put`, `Patch`, `Delete`) | automatic |
| Operation served by a custom controller (`controller: ...`) | only when listed in `controleonline.mcp.api_custom_tools` |
| Plain Symfony route API Platform never describes (e.g. `ShippingLabelController`) | only when listed in `controleonline.mcp.api_custom_tools`; the allowlist entry stands alone, no API Platform metadata needed |
| `openapi: false`, `NotExposed`, `extraProperties: {mcp: false}` | never |
| Paths in `controleonline.mcp.api_excluded_paths` (`/mcp`, `/oauth`, `/.well-known`, `/_`, `/docs`, `/token`…) | never |
| Resources in `controleonline.mcp.api_excluded_resources` | never |
| Operation whose `security` denies the current user | not listed (the API checks it again on the call) |
| `POST`/`PUT`/`PATCH`/`DELETE` | only when writes are enabled — see [Writes](#writes-least-privilege) |

Tool names: `api_<resource>_<action>`, with `list` (collection), `get`, `create`, `replace` (PUT), `update`
(PATCH) and `delete`; a second operation of the same kind gets the path appended
(`api_people_list_people_emails`). Custom endpoints: `api_<resource>_<action>_<path>` or the configured `name`.

## `api_list`

Lists every available endpoint grouped by resource: tool, method, path, kind (`rest`/`custom`) and description.
Optional arguments: `resource` (e.g. `People`) and `kind`.

## Calling a tool

- Path parameters (`{id}`) and collection filters (`name`, `order[name]`, `id[]`…) plus `page`/`itemsPerPage` are
  top-level arguments; the JSON payload of create/update goes in `body` (relations as IRIs, e.g. `"/people/1"`).
- Arguments are checked against the tool schema (unknown, missing, wrong type) before the API is called.
- The endpoint runs as a sub-request of the API kernel with the user already authenticated on `/mcp` and the
  tenant (`app-domain` header/attribute, `Accept-Language`); credentials (`Authorization`, `API-TOKEN`, cookies) are
  not copied. Validation, resource security and error handling are the API's own. API errors return
  `isError: true` with `{"status": <http status>, "error": <API error body>}`.

## Writes (least privilege)

Security review of api-community#549: the sub-request reuses the `/mcp` authentication against the whole API, so
the mutations (`*_create`, `*_replace`, `*_update`, `*_delete`, custom `POST`/`PUT`/`PATCH`/`DELETE`) need every gate:

1. REST mutations: `controleonline.mcp.api_write_enabled: true` in the app config (default `false`). A custom
   endpoint allowlisted with `write: true` does not need this global switch — one reviewed endpoint must not expose
   every REST mutation;
2. the MCP server allows writes (`$readOnly: false`);
3. an OAuth caller (`oauth_scopes` on the `/mcp` request) has the `mcp:write` scope. A token with only `mcp:read`
   sees and calls the reads only. Callers authenticated by `API-TOKEN`/session already reach the whole API.

Each tool carries the MCP annotations `readOnlyHint` / `destructiveHint`. The AI chat (`McpChatToolbox`) never lists
nor runs a tool with `readOnlyHint: false`: a prompt injection cannot turn into a mutation of API data.

## Security rules for resources

`access_control` of `security.yaml` is **not** evaluated on a sub-request: a path/role rule there does not protect
the `api_*` tools. Protect a resource with the `security` expression of the operation (API Platform), which runs on
the sub-request and also hides the tool from `tools/list` when it denies the user.

## Allowlisting a custom controller

Defaults ship in this package's `config/services/services.yaml` (Mercado Livre shipping labels:
`api_mercadolivre_shipments_pending`, `api_mercadolivre_shipments_labels` with `write: true`,
`api_mercadolivre_shipments_scan`, `api_mercadolivre_labels_settings` — the endpoint itself checks `ROLE_HUMAN`
and company access). A new custom endpoint is registered the same way, in this package or overridden by the app
config (e.g. `config/packages/mcp.yaml` of api-community):

```yaml
parameters:
    controleonline.mcp.api_custom_tools:
        'GET /people/companies/my':
            name: api_people_my_companies             # optional
            description: 'Companies the user can access, with their configs.'
            query:                                      # optional, JSON Schema per query parameter
                search: { type: string }
        'POST /orders/{id}/checkout':
            description: 'Closes the cart of the order and creates its invoice.'
            write: true                                 # mutation: mcp:write required, no global switch
            body:                                       # optional JSON payload, required fields enforced
                type: object
                required: [payment]
                properties: { payment: { type: string } }
```

The key is `METHOD /path` exactly as declared in the operation/route, without `{._format}`. `resource` groups the
tool in `api_list`; `required` lists required query/path parameters; body `required`/`properties`/`items`/
`additionalProperties: false` are validated before the API is called.

## Code

- `ApiPlatformMcpApiCatalog` — reads the API Platform metadata (`McpApiCatalogInterface`).
- `McpApiTools` — the tool provider (`api_list` + one tool per endpoint, validation).
- `McpApiRequestDispatcher` — runs the endpoint through the API kernel.
