<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * Endpoints of the API that the MCP may expose as tools (api-community#549).
 *
 * Read again on every tools/list, so an endpoint added to the API shows up without touching the MCP.
 * Each operation is one HTTP endpoint:
 * - kind "rest": a resource operation described by API Platform (added automatically);
 * - kind "custom": an operation served by a custom controller (only when configured in the allowlist).
 *
 * Operations the current user may not call (resource security) and internal endpoints are left out.
 *
 * @phpstan-type McpApiOperation array{
 *     resource: string,
 *     method: string,
 *     path: string,
 *     collection: bool,
 *     kind: 'rest'|'custom',
 *     description: string,
 *     query: array<string, array<string, mixed>>,
 *     body: array<string, mixed>|null,
 *     name?: string
 * }
 */
interface McpApiCatalogInterface
{
    /** @return list<McpApiOperation> */
    public function operations(): array;
}
