<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * Central company check of every MCP tools/call (api-platform-mcp#284): a company argument outside
 * list_my_companies (direct links only, locked to the tenant on /mcp/{tenant}) is denied before any
 * tool runs, so no provider (Trello, integrations, api_* catalog, ...) can widen the scope with its own
 * access rule (e.g. the commercial chain of canAccessCompany()).
 */
final class McpCompanyArgumentGuard
{
    /**
     * Arguments that name a ControleOnline company (People id): company_id, provider_id (Mercado Livre
     * api_* tools name the seller company so) and destination_company_id.
     */
    private const COMPANY_ARGUMENTS = ['company_id', 'provider_id', 'destination_company_id'];

    /**
     * Super-admin C3PO monitor tools: their company_id is a C3PO monitor id, not a ControleOnline company,
     * so the company scope does not apply (the tools check the super admin themselves).
     */
    private const EXTERNAL_COMPANY_ID_TOOLS = ['c3po_companies', 'c3po_services', 'c3po_service', 'c3po_incidents'];

    /**
     * Company arguments are read at the top level or inside body/payload. Ids may be integers, numeric
     * strings or /people/{id} IRIs; any other value is denied (fail-closed).
     *
     * @param array<string, mixed> $arguments
     * @return int|null the first company id outside the scope, or null when the call may proceed
     */
    public static function firstOutsideScope(
        string $toolName,
        array $arguments,
        ?McpCompanyScopeProviderInterface $scopeProvider
    ): ?int {
        // No scope provider wired (monitor-only apps, unit tests): nothing to compare against.
        if ($scopeProvider === null || in_array($toolName, self::EXTERNAL_COMPANY_ID_TOOLS, true)) {
            return null;
        }

        $requested = self::requestedCompanyIds($arguments);
        if ($requested === []) {
            return null;
        }

        $allowed = array_map(
            static fn (array $company): int => (int) $company['id'],
            $scopeProvider->listForCurrentUser()
        );
        foreach ($requested as $id) {
            // An unparseable value (0) is never an operable company.
            if (!in_array($id, $allowed, true)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return list<int>
     */
    private static function requestedCompanyIds(array $arguments): array
    {
        $requested = [];
        foreach ([$arguments, $arguments['body'] ?? null, $arguments['payload'] ?? null] as $level) {
            if (!is_array($level)) {
                continue;
            }
            foreach (self::COMPANY_ARGUMENTS as $key) {
                if (!array_key_exists($key, $level) || $level[$key] === null || $level[$key] === '') {
                    continue;
                }
                $requested[] = self::companyId($level[$key]);
            }
        }

        return $requested;
    }

    private static function companyId(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('#^(?:/people/)?(\d+)$#', trim($value), $match) === 1) {
            return (int) $match[1];
        }

        return 0;
    }
}
