# API endpoints as MCP tools (`api_list`)

Origin: [api-community#549](https://github.com/ControleOnline/api-community/issues/549).

Every API endpoint can be called through the MCP (`/mcp`) as a tool. The tools are built on every `tools/list`
from the API Platform metadata, so a new endpoint shows up without any change in the MCP.

## What becomes a tool

| Endpoint | Tool |
| --- | --- |
| REST operation described by API Platform (`Get`, `GetCollection`, `Post`, `Put`, `Patch`, `Delete`) | automatic |
| Operation served by a custom controller (`controller: ...`) | only when listed in `controleonline.mcp.api_custom_tools` |
| `openapi: false`, `NotExposed`, `extraProperties: {mcp: false}` | never |
| Paths in `controleonline.mcp.api_excluded_paths` (`/mcp`, `/oauth`, `/.well-known`, `/_`, `/docs`, `/token`…) | never |
| Resources in `controleonline.mcp.api_excluded_resources` | never |
| Operation whose `security` denies the current user | not listed (the API checks it again on the call) |
| `POST`/`PUT`/`PATCH`/`DELETE` while the MCP is read-only | not listed |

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
- The endpoint runs as a sub-request of the API kernel with the caller's credentials and tenant: validation,
  resource security and error handling are the API's own. API errors return `isError: true` with
  `{"status": <http status>, "error": <API error body>}`.

## Allowlisting a custom controller

In the app config (e.g. `config/packages/mcp.yaml` of api-community):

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
            body:                                       # optional JSON payload
                type: object
                properties: { payment: { type: string } }
```

The key is `METHOD /path` exactly as declared in the operation, without `{._format}`.

## Code

- `ApiPlatformMcpApiCatalog` — reads the API Platform metadata (`McpApiCatalogInterface`).
- `McpApiTools` — the tool provider (`api_list` + one tool per endpoint, validation).
- `McpApiRequestDispatcher` — runs the endpoint through the API kernel.
