<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Companies the current user may query through the MCP read tools: the companies where he works; for the
 * super admin, every company of the main company's commercial chain (app-community#1778). In that case
 * isUnrestricted() is true and the read tools skip the per-module "my companies" security filter (the
 * company scope below still applies).
 */
final class PeopleRoleCompanyScopeProvider implements McpCompanyScopeProviderInterface, McpPlatformAdminAwareInterface
{
    public function __construct(
        private readonly PeopleRoleService $peopleRoleService,
        private readonly ?TokenStorageInterface $tokens = null,
        private readonly ?McpChatAppIdentity $appIdentity = null,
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

        return $companies;
    }
}
