<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\EventSubscriber\McpTenantDomainSubscriber;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Operable companies of the current user for every MCP tool: list_my_companies and the company_id check of
 * the read and write tools (api-platform-mcp#284).
 *
 * - Only the companies the user is directly linked to as a person (owner, employee, ...). Companies of the
 *   commercial chain (clients, providers, franchisees, branches) are never operable companies, not even for
 *   the super admin: a client company is only returned by a clients query, with its link type.
 * - On the tenant endpoint `/mcp/{tenant.domain}` the scope is also locked to the tenant company, fail-closed.
 * - An OAuth token issued with an organization selection (`company_ids` claim, ui-login#85) narrows the scope to
 *   the ticked companies. Tokens without the claim (legacy grants) keep the scope above.
 *
 * isUnrestricted() still lets the super admin skip the per-module "my companies" security filter; the company
 * scope below always applies.
 */
final class PeopleRoleCompanyScopeProvider implements McpCompanyScopeProviderInterface, McpPlatformAdminAwareInterface
{
    /** Set by api-platform-users OAuthAccessTokenAuthenticator from the signed `company_ids` claim. */
    public const OAUTH_COMPANY_IDS_ATTRIBUTE = 'oauth_company_ids';

    public function __construct(
        private readonly PeopleRoleService $peopleRoleService,
        private readonly ?TokenStorageInterface $tokens = null,
        private readonly ?McpChatAppIdentity $appIdentity = null,
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    public function isUnrestricted(): bool
    {
        if ($this->tokens?->getToken()?->hasAttribute(McpChatAppIdentity::SCOPE)) {
            return false;
        }
        $people = $this->peopleRoleService->getCurrentPeople();

        return $people instanceof People && $this->peopleRoleService->isSuperAdmin($people);
    }

    public function listForCurrentUser(): array
    {
        // Never getPanelCompanies(): the super admin does not widen the operable companies to the chain.
        $source = $this->tokens?->getToken()?->hasAttribute(McpChatAppIdentity::SCOPE)
            ? ($this->appIdentity?->roles()->getAccessibleCompaniesForPeople() ?? [])
            : $this->peopleRoleService->getAccessibleCompaniesForPeople();

        $tenantCompanyId = null;
        if ($this->isTenantEndpoint()) {
            try {
                $tenantCompanyId = (int) $this->peopleRoleService->getMainCompany()->getId();
            } catch (\Throwable) {
                return [];
            }
            if ($tenantCompanyId <= 0) {
                return [];
            }
        }

        $selectedCompanyIds = $this->oauthSelectedCompanyIds();
        if ($selectedCompanyIds === []) {
            return [];
        }

        $companies = [];
        foreach ($source as $company) {
            if (!$company instanceof People || $company->getId() === null) {
                continue;
            }
            if ($tenantCompanyId !== null && (int) $company->getId() !== $tenantCompanyId) {
                continue;
            }
            if ($selectedCompanyIds !== null && !in_array((int) $company->getId(), $selectedCompanyIds, true)) {
                continue;
            }

            $companies[] = [
                'id' => (int) $company->getId(),
                'name' => (string) $company->getName(),
                'alias' => (string) $company->getAlias(),
            ];
        }

        return $companies;
    }

    /**
     * Organizations ticked on the OAuth consent. Null = no selection (legacy token, API token, chat app);
     * an empty list = malformed selection, which denies every company (fail-closed).
     *
     * @return list<int>|null
     */
    private function oauthSelectedCompanyIds(): ?array
    {
        $request = $this->requestStack?->getMainRequest();
        if ($request === null || !$request->attributes->has(self::OAUTH_COMPANY_IDS_ATTRIBUTE)) {
            return null;
        }

        $value = $request->attributes->get(self::OAUTH_COMPANY_IDS_ATTRIBUTE);
        if (!is_array($value)) {
            return [];
        }
        $ids = [];
        foreach ($value as $id) {
            if (!is_int($id) || $id < 1) {
                return [];
            }
            $ids[] = $id;
        }

        return $ids;
    }

    private function isTenantEndpoint(): bool
    {
        $request = $this->requestStack?->getMainRequest();

        return $request !== null
            && trim((string) $request->attributes->get(McpTenantDomainSubscriber::TENANT_ATTRIBUTE, '')) !== '';
    }
}
