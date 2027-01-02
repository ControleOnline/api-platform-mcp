<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\{People, PeopleDomain, PeopleLink, User};
use ControleOnline\EventSubscriber\McpTenantDomainSubscriber;
use ControleOnline\Service\{DomainService, McpChatAppIdentity, McpCompanyArgumentGuard, PeopleRoleCompanyScopeProvider, PeopleRoleService};
use Doctrine\DBAL\Connection;
use Doctrine\ORM\{EntityManagerInterface, EntityRepository};
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\{Request, RequestStack};
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * api-platform-mcp#284: operable companies are only the user's own companies; the commercial chain
 * (a client company such as the Jaguncos -> Elfa case) is never an operable company, not even for the
 * super admin, and the tenant endpoint locks the scope to the tenant company.
 */
final class PeopleRoleCompanyScopeProviderTest extends TestCase
{
    private const TENANT = 1;
    private const CLIENT_COMPANY = 1814;

    private People $tenant;
    private People $client;
    private People $user;
    private TokenStorage $tokens;
    private RequestStack $requests;
    private PeopleRoleService $roles;
    /** @var array<int, list<PeopleLink>> links by people id (people_link.people) */
    private array $byPeople = [];
    /** @var list<PeopleLink> */
    private array $all = [];

    protected function setUp(): void
    {
        $this->tenant = $this->company(self::TENANT, 'Jaguncos');
        $this->client = $this->company(self::CLIENT_COMPANY, 'Client company');
        $this->user = $this->identified(new People(), 7);
        $this->user->setEnabled(true);

        $this->tokens = new TokenStorage();
        $this->tokens->setToken(new UsernamePasswordToken($this->identified(new User(), 70)->setPeople($this->user), 'api'));

        $domain = $this->createStub(DomainService::class);
        $peopleDomain = $this->createStub(PeopleDomain::class);
        $peopleDomain->method('getPeople')->willReturn($this->tenant);
        $domain->method('getPeopleDomain')->willReturn($peopleDomain);
        $domain->method('getDomain')->willReturn('erp.tenant.example');

        $db = $this->createStub(Connection::class);
        $db->method('getDatabase')->willReturn('synthetic');
        $links = $this->createStub(EntityRepository::class);
        $links->method('findBy')->willReturnCallback(function (array $criteria): array {
            if (isset($criteria['people'])) {
                return $this->byPeople[$criteria['people']->getId()] ?? [];
            }
            $companies = array_map(static fn (People $c): ?int => $c->getId(), (array) ($criteria['company'] ?? []));
            $types = (array) ($criteria['linkType'] ?? []);

            return array_values(array_filter($this->all, static fn (PeopleLink $l): bool => in_array($l->getCompany()->getId(), $companies, true)
                && ($types === [] || in_array($l->getLinkType(), $types, true))));
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        $em->method('getRepository')->willReturnMap([[PeopleLink::class, $links]]);

        $this->roles = (new McpChatAppIdentity($em, $this->tokens, $domain, 'unit-test'))->roles();
        $this->requests = new RequestStack();

        // Jaguncos case: the user owns the tenant company; the client company is only a client of the tenant.
        $this->link($this->user, $this->tenant, 'owner');
        $this->link($this->client, $this->tenant, 'client');
    }

    public function testSuperAdminOwnerListsOnlyHisCompanyNeverTheChainClient(): void
    {
        $scope = $this->scope();

        self::assertTrue($this->roles->isSuperAdmin($this->user));
        // The chain still holds the client company: it is reachable by a clients query, not as operable company.
        self::assertContains(self::CLIENT_COMPANY, array_map(static fn (People $c): int => (int) $c->getId(), $this->roles->getPanelCompanies()));
        self::assertSame([self::TENANT], array_column($scope->listForCurrentUser(), 'id'));
    }

    public function testCompanyIdOfTheClientIsOutsideTheScopeOnBothEndpoints(): void
    {
        // Read and write tools deny any company_id that is not in listForCurrentUser() (fail-closed).
        foreach ([null, 'erp.tenant.example'] as $tenantDomain) {
            $ids = array_column($this->scope($tenantDomain)->listForCurrentUser(), 'id');
            self::assertNotContains(self::CLIENT_COMPANY, $ids);
            self::assertContains(self::TENANT, $ids);
        }
    }

    public function testTenantEndpointLocksTheScopeToTheTenantCompany(): void
    {
        $other = $this->company(66, 'Other company');
        $this->link($other, $this->tenant, 'client');
        $this->link($this->user, $other, 'employee');

        // Without tenant (/mcp) the user keeps every company he is directly linked to.
        self::assertSame([self::TENANT, 66], array_column($this->scope()->listForCurrentUser(), 'id'));
        // Tenant endpoint (/mcp/{tenant}): only the tenant company, also for the super admin.
        self::assertSame([self::TENANT], array_column($this->scope('erp.tenant.example')->listForCurrentUser(), 'id'));
    }

    public function testTenantEndpointFailsClosedWhenTheUserIsNotLinkedToTheTenant(): void
    {
        $other = $this->company(66, 'Other company');
        $this->link($other, $this->tenant, 'client');
        $this->byPeople[7] = [];
        $this->link($this->user, $other, 'employee');

        self::assertSame([66], array_column($this->scope()->listForCurrentUser(), 'id'));
        self::assertSame([], $this->scope('erp.tenant.example')->listForCurrentUser());
    }

    public function testConsentSelectionNarrowsTheScopeAndDeniesUntickedCompaniesInEveryTool(): void
    {
        $other = $this->company(66, 'Other company');
        $this->link($other, $this->tenant, 'client');
        $this->link($this->user, $other, 'employee');

        // ui-login#85: only company 66 was ticked on the OAuth consent.
        $scope = $this->scope(null, [66]);
        self::assertSame([66], array_column($scope->listForCurrentUser(), 'id'));
        // list_my_companies and the read/write company_id check share listForCurrentUser().
        self::assertSame(self::TENANT, McpCompanyArgumentGuard::firstOutsideScope('list_orders', ['company_id' => self::TENANT], $scope));
        self::assertSame(self::TENANT, McpCompanyArgumentGuard::firstOutsideScope('create_order', ['body' => ['provider_id' => '/people/' . self::TENANT]], $scope));
        self::assertNull(McpCompanyArgumentGuard::firstOutsideScope('list_orders', ['company_id' => 66], $scope));
    }

    public function testConsentSelectionNeverWidensTheScope(): void
    {
        // A selection naming the chain client (or any foreign id) adds nothing.
        self::assertSame([self::TENANT], array_column($this->scope(null, [self::TENANT, self::CLIENT_COMPANY])->listForCurrentUser(), 'id'));
        // On the tenant endpoint the tenant lock still applies on top of the selection.
        $other = $this->company(66, 'Other company');
        $this->link($other, $this->tenant, 'client');
        $this->link($this->user, $other, 'employee');
        self::assertSame([], $this->scope('erp.tenant.example', [66])->listForCurrentUser());
        self::assertSame([self::TENANT], array_column($this->scope('erp.tenant.example', [self::TENANT, 66])->listForCurrentUser(), 'id'));
    }

    public function testMalformedSelectionFailsClosedAndLegacyTokenKeepsTheScope(): void
    {
        foreach (['1', [0], ['1'], [self::TENANT, -3], []] as $malformed) {
            self::assertSame([], $this->scope(null, $malformed)->listForCurrentUser(), json_encode($malformed));
        }
        // No attribute = token issued before the consent selection existed.
        self::assertSame([self::TENANT], array_column($this->scope()->listForCurrentUser(), 'id'));
    }

    private function scope(?string $tenantDomain = null, mixed $oauthCompanyIds = null): PeopleRoleCompanyScopeProvider
    {
        $request = Request::create('https://api.example/mcp' . ($tenantDomain !== null ? '/' . $tenantDomain : ''));
        if ($tenantDomain !== null) {
            $request->attributes->set(McpTenantDomainSubscriber::TENANT_ATTRIBUTE, $tenantDomain);
        }
        if ($oauthCompanyIds !== null) {
            $request->attributes->set(PeopleRoleCompanyScopeProvider::OAUTH_COMPANY_IDS_ATTRIBUTE, $oauthCompanyIds);
        }
        while ($this->requests->pop() !== null) {
        }
        $this->requests->push($request);

        return new PeopleRoleCompanyScopeProvider($this->roles, $this->tokens, null, $this->requests);
    }

    private function company(int $id, string $name): People
    {
        $company = $this->identified(new People(), $id);
        $company->setEnabled(true);
        $company->setName($name);
        $company->setPeopleType('J');

        return $company;
    }

    private function link(People $people, People $company, string $type): void
    {
        $link = new PeopleLink();
        $link->setEnabled(true);
        $link->setPeople($people);
        $link->setCompany($company);
        $link->setLinkType($type);
        $this->byPeople[(int) $people->getId()][] = $link;
        $this->all[] = $link;
    }

    private function identified(object $entity, int $id): object
    {
        (new \ReflectionProperty($entity, 'id'))->setValue($entity, $id);

        return $entity;
    }
}
