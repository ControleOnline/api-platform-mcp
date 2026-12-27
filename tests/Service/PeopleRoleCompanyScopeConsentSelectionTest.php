<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\PeopleRoleCompanyScopeProvider;
use ControleOnline\Service\PeopleRoleService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * ui-login#85 (item 2 of api-platform-mcp#284): the organizations ticked on the OAuth consent narrow the
 * operable companies. list_my_companies and the central company_id check of every read/write tool read
 * listForCurrentUser(), so an unticked organization is denied everywhere.
 */
final class PeopleRoleCompanyScopeConsentSelectionTest extends TestCase
{
    public function testLegacyTokenWithoutSelectionKeepsTheWholeScope(): void
    {
        self::assertSame([3, 7], $this->ids($this->provider(null)));
    }

    public function testPartialSelectionDeniesTheUntickedOrganization(): void
    {
        self::assertSame([7], $this->ids($this->provider([7])));
    }

    public function testSelectionNeverWidensBeyondTheUserScope(): void
    {
        self::assertSame([], $this->ids($this->provider([99])));
        self::assertSame([3], $this->ids($this->provider([3, 99])));
    }

    public function testUnreadableSelectionFailsClosed(): void
    {
        self::assertSame([], $this->ids($this->provider('3,7')));
    }

    private function provider(mixed $selection): PeopleRoleCompanyScopeProvider
    {
        $roles = $this->createStub(PeopleRoleService::class);
        $roles->method('getAccessibleCompaniesForPeople')->willReturn([
            $this->company(3, 'Matriz Ltda'),
            $this->company(7, 'Filial ME'),
        ]);

        $request = Request::create('/mcp', 'POST');
        if ($selection !== null) {
            $request->attributes->set(PeopleRoleCompanyScopeProvider::OAUTH_COMPANY_IDS_ATTRIBUTE, $selection);
        }
        $requests = new RequestStack();
        $requests->push($request);

        return new PeopleRoleCompanyScopeProvider($roles, null, null, $requests);
    }

    /** @return list<int> */
    private function ids(PeopleRoleCompanyScopeProvider $provider): array
    {
        return array_column($provider->listForCurrentUser(), 'id');
    }

    private function company(int $id, string $name): People
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn($id);
        $company->method('getName')->willReturn($name);
        $company->method('getAlias')->willReturn($name);

        return $company;
    }
}
