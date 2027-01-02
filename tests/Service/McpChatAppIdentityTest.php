<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\{People, PeopleDomain, PeopleLink, Task, TaskInteration, User};
use ControleOnline\Service\{DomainService, McpChatCompanyChoice, McpServerService, McpChatToolbox, StatusService, McpChatAppIdentity, McpChatContact, McpChatTickets, PeopleRoleCompanyScopeProvider, PeopleService};
use Doctrine\DBAL\Connection;
use Doctrine\ORM\{EntityManagerInterface, EntityRepository};
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class McpChatAppIdentityTest extends TestCase
{
    private Task $task;
    private TaskInteration $row;
    private User $user;
    private TokenStorage $tokens;
    private McpChatAppIdentity $identity;
    private McpChatContact $contact;
    private People $platform;
    private array $links = [];

    private function identified(object $entity, int $id): object
    {
        (new \ReflectionProperty($entity, 'id'))->setValue($entity, $id);
        return $entity;
    }

    protected function setUp(): void
    {
        $client = $this->identified(new People(), 11);
        $this->platform = $this->identified(new People(), 22);
        $client->setEnabled(true);
        $this->platform->setEnabled(true);
        $this->user = $this->identified(new User(), 33)->setPeople($client);
        $this->task = $this->identified(new Task(), 44)->setClient($client)->setProvider($this->platform)
            ->setRegisteredBy($client)->setType('support')->setAnnounce([McpChatTickets::VIA_APP]);
        $this->row = $this->identified(new TaskInteration(), 55)->setTask($this->task)
            ->setRegisteredBy($client)->setVisibility('public');
        $this->row->setBody('Quanto vendi nesta semana por Pix?');

        $this->tokens = new TokenStorage();
        $this->tokens->setToken(new UsernamePasswordToken($this->user, 'api'));
        $domain = $this->createStub(DomainService::class);
        $peopleDomain = $this->createStub(PeopleDomain::class);
        $peopleDomain->method('getPeople')->willReturn($this->platform);
        $domain->method('getPeopleDomain')->willReturn($peopleDomain);
        $em = $this->createStub(EntityManagerInterface::class);
        $db = $this->createStub(Connection::class);
        $db->method('getDatabase')->willReturn('synthetic');
        $em->method('getConnection')->willReturn($db);
        $rows = $this->createStub(EntityRepository::class);
        $rows->method('findOneBy')->willReturn($this->row);
        $users = $this->createStub(EntityRepository::class);
        $users->method('find')->willReturn($this->user);
        $links = $this->createStub(EntityRepository::class);
        $links->method('findBy')->willReturnCallback(fn ($criteria) => $this->links[$criteria['people']->getId()] ?? []);
        $em->method('getRepository')->willReturnMap([
            [User::class, $users], [TaskInteration::class, $rows], [PeopleLink::class, $links],
        ]);
        $this->identity = new McpChatAppIdentity($em, $this->tokens, $domain, 'unit-test');
        $this->contact = new McpChatContact($em, $this->identity->roles(), $this->createStub(PeopleService::class), null, $this->identity);
    }

    private function link(int $personId, People $company, string $type): void
    {
        $link = new PeopleLink();
        $link->setEnabled(true);
        $link->setCompany($company);
        $link->setLinkType($type);
        $this->links[$personId][] = $link;
    }

    public function testManualAndQueuedRequestsUseOnlySignedCustomer(): void
    {
        self::assertNull($this->identity->requester($this->task, 55, false));
        $this->identity->stamp($this->row);
        $this->tokens->setToken(new UsernamePasswordToken(new User(), 'analyst'));
        self::assertNull($this->contact->dataUser($this->task));
        self::assertSame($this->user, $this->identity->requester($this->task, 55, false));
        self::assertSame($this->user, $this->identity->requester($this->task, 0, true));
        self::assertNull($this->identity->requester($this->task, 56, false));
        $this->row->setBody('Changed after enqueue');
        self::assertNull($this->identity->requester($this->task, 0, true));
    }

    public function testDifferentAuthorAndMixedChannelFailClosed(): void
    {
        $this->identity->stamp($this->row);
        $this->row->setRegisteredBy($this->platform);
        self::assertNull($this->identity->requester($this->task, 55, false));
        $this->row->setRegisteredBy($this->user->getPeople());
        $this->task->setAnnounce(['via:app', '5511999990000']);
        self::assertNull($this->identity->requester($this->task, 55, false));
        self::assertFalse(McpChatContact::verifiedChannel($this->task));
        self::assertStringNotContainsString('não é verificado (e-mail)', $this->contact->prompt($this->task));
    }

    public function testActiveCompaniesAndRevocationWithinWorker(): void
    {
        $this->identity->stamp($this->row);
        $token = new UsernamePasswordToken($this->identity->requester($this->task, 0, true), 'mcp_chat');
        $token->setAttribute(McpChatAppIdentity::SCOPE, $this->task);
        $this->tokens->setToken($token);
        $scope = new PeopleRoleCompanyScopeProvider($this->identity->roles(), $this->tokens, $this->identity);
        self::assertNull($this->contact->dataUser($this->task));
        $this->link(11, $this->platform, 'owner');
        self::assertFalse($scope->isUnrestricted());
        self::assertNull($this->contact->superAdmin($this->task));
        self::assertSame([22], array_column($scope->listForCurrentUser(), 'id'));
        $second = $this->identified(new People(), 66);
        $second->setEnabled(true);
        $this->link(11, $second, 'employee');
        $this->link(66, $this->platform, 'client');
        self::assertSame([22, 66], array_column($scope->listForCurrentUser(), 'id'));
        self::assertStringContainsString('pergunte qual empresa', $this->contact->prompt($this->task));
        self::assertStringContainsString('Pix', $this->contact->prompt($this->task));
        $this->links = [];
        self::assertNull($this->contact->dataUser($this->task));
        self::assertSame([], $scope->listForCurrentUser());
    }

    public function testPixFilterAndOtherCompaniesNeverFallBackToUnfilteredSales(): void
    {
        $this->link(11, $this->platform, 'employee');
        $this->identity->stamp($this->row);
        $token = new UsernamePasswordToken($this->identity->requester($this->task, 55, false), 'mcp_chat');
        $token->setAttribute(McpChatAppIdentity::SCOPE, $this->task);
        $this->tokens->setToken($token);
        $server = $this->createMock(McpServerService::class);
        $server->expects(self::never())->method('handle');
        $tools = new McpChatToolbox($this->createStub(EntityManagerInterface::class), $server,
            $this->createStub(StatusService::class), contact: $this->contact);
        $execute = $tools->executor(McpChatToolbox::CHANNEL_CUSTOMER, $this->task, $this->platform);
        self::assertStringContainsString('Filtro indisponível', $execute('query_business_data', [
            'dataset' => 'sales', 'from' => '2026-12-14', 'to' => '2026-12-19', 'payment_method' => 'Pix',
        ]));
        $this->expectException(\InvalidArgumentException::class);
        $execute('query_business_data', ['dataset' => 'sales', 'company_id' => 999]);
    }

    public function testUnsignedAndCrossPlatformRequestsCannotBorrowAnAnalystLogin(): void
    {
        $this->tokens->setToken(new UsernamePasswordToken((new User())->setPeople($this->platform), 'analyst'));
        $this->identity->stamp($this->row);
        self::assertNull($this->row->getExternalId());
        $this->tokens->setToken(new UsernamePasswordToken($this->user, 'api'));
        $this->identity->stamp($this->row);
        $this->task->setProvider($this->identified(new People(), 77));
        self::assertNull($this->identity->requester($this->task, 0, true));
    }

    public function testModelCannotSelectAnotherAccessibleCompanyOnItsOwn(): void
    {
        $this->platform->setName('Empresa Azul');
        $second = $this->identified(new People(), 66);
        $second->setName('Empresa Verde');
        $second->setEnabled(true);
        $this->link(11, $this->platform, 'employee');
        $this->link(11, $second, 'employee');
        $this->link(66, $this->platform, 'client');
        $this->identity->stamp($this->row);
        $token = new UsernamePasswordToken($this->identity->requester($this->task, 55, false, $verified), 'mcp_chat');
        $token->setAttribute(McpChatAppIdentity::SCOPE, $this->task);
        $this->tokens->setToken($token);
        $companies = [$this->platform, $second];
        self::assertTrue(McpChatCompanyChoice::needsChoice($verified->getBody()));
        self::assertTrue(McpChatCompanyChoice::needsChoice('Quero consultar vendas por Pix de outra empresa.'));
        self::assertFalse(McpChatCompanyChoice::needsChoice('Quantas empresas tenho?'));
        self::assertNull(McpChatCompanyChoice::selected('Outra, diferente da Empresa Azul', $companies));
        self::assertNull(McpChatCompanyChoice::selected('Empresa Azul ou Empresa Verde', $companies));
        self::assertSame(66, McpChatCompanyChoice::selected('Empresa Verde', $companies));
        $server = $this->createMock(McpServerService::class);
        $server->expects(self::never())->method('handle');
        $tools = new McpChatToolbox($this->createStub(EntityManagerInterface::class), $server,
            $this->createStub(StatusService::class), contact: $this->contact);
        $execute = $tools->executor(McpChatToolbox::CHANNEL_CUSTOMER, $this->task, $this->platform);
        self::assertSame(McpChatCompanyChoice::QUESTION, $execute('query_business_data', ['company_id' => 66]));
        $token->setAttribute(McpChatCompanyChoice::ATTRIBUTE, 22);
        $this->expectException(\InvalidArgumentException::class);
        $execute('query_business_data', ['company_id' => 66]);
    }
}
