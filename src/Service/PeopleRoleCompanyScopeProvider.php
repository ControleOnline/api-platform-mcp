<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Companies the current user may query through the MCP read tools: the companies where he works; for the
 * super admin, every company of the main company's commercial chain (app-community#1778). In that case
 * isUnrestricted() is true and the read tools skip the per-module "my companies" security filter (the
 * company scope below still applies).
 */
final class PeopleRoleCompanyScopeProvider implements McpCompanyScopeProviderInterface
{
    /** Set by api-platform-users OAuthTenantRequestListener (OAuthCompanySelection::REQUEST_ATTRIBUTE). */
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
        if ($this->tokens?->getToken()?->hasAttribute(McpChatAppIdentity::SCOPE)) {
            $source = $this->appIdentity?->roles()->getAccessibleCompaniesForPeople() ?? [];
        } else {
            $source = $this->isUnrestricted()
                ? $this->peopleRoleService->getPanelCompanies()
                : $this->peopleRoleService->getAccessibleCompaniesForPeople();
        }

        $companies = [];
        foreach ($source as $company) {
            if (!$company instanceof People || $company->getId() === null) {
                continue;
            }

            $companies[] = [
                'id' => (int) $company->getId(),
                'name' => (string) $company->getName(),
                'alias' => (string) $company->getAlias(),
            ];
        }

        return $this->applyOAuthConsentSelection($companies);
    }

    /**
     * Organizations ticked on the OAuth consent screen (ui-login#85, item 2 of api-platform-mcp#284): the signed
     * `companies` claim, exposed by api-platform-users OAuthTenantRequestListener as a request attribute. The
     * selection only narrows the scope; a legacy token without the claim keeps the scope above.
     *
     * @param list<array{id: int, name: string, alias: string}> $companies
     * @return list<array{id: int, name: string, alias: string}>
     */
    private function applyOAuthConsentSelection(array $companies): array
    {
        $request = $this->requestStack?->getMainRequest();
        if ($request === null || !$request->attributes->has(self::OAUTH_COMPANY_IDS_ATTRIBUTE)) {
            return $companies;
        }

        $selected = $request->attributes->get(self::OAUTH_COMPANY_IDS_ATTRIBUTE);
        if (!is_array($selected)) {
            // Fail closed: a present but unreadable selection never widens to the full scope.
            return [];
        }
        $selected = array_map('intval', $selected);

        return array_values(array_filter(
            $companies,
            static fn (array $company): bool => in_array($company['id'], $selected, true)
        ));
    }
}
