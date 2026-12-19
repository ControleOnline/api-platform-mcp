<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\Document;
use ControleOnline\Entity\Email;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Service\McpChatContact;
use ControleOnline\Service\PeopleRoleService;
use ControleOnline\Service\PeopleService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class McpChatContactTest extends TestCase
{
    public function testStatus(): void
    {
        self::assertSame('identified', McpChatContact::status(true, false, false));
        self::assertSame('identified', McpChatContact::status(false, true, false));
        self::assertSame('pre_registered', McpChatContact::status(false, false, true));
        self::assertSame('unknown', McpChatContact::status(false, false, false));
    }

    public function testOnlyWhatsAppIsAVerifiedChannel(): void
    {
        self::assertTrue(McpChatContact::verifiedChannel($this->task(['5511999990000', 'conn:1'])));
        self::assertFalse(McpChatContact::verifiedChannel($this->task(['cliente@exemplo.com', 'conn:2'])));
        self::assertFalse(McpChatContact::verifiedChannel($this->task(['conn:1'])));
        self::assertFalse(McpChatContact::verifiedChannel($this->task([])));
    }

    public function testUnknownContactIsAskedForPreRegistration(): void
    {
        $text = McpChatContact::describe($this->profile('unknown'), false, true);

        self::assertStringContainsString('NÃO IDENTIFICADO', $text);
        self::assertStringContainsString('register_contact', $text);
        self::assertStringNotContainsString('query_business_data', $text);
    }

    public function testIdentifiedContactWithDataAccessListsCompaniesAndTools(): void
    {
        $profile = $this->profile('identified', [['id' => 7, 'name' => 'Alemac', 'link' => 'owner']], true);
        $text = McpChatContact::describe($profile, true, true);

        self::assertStringContainsString('IDENTIFICADO', $text);
        self::assertStringContainsString('Alemac (company_id 7, owner)', $text);
        self::assertStringContainsString('query_business_data', $text);
    }

    public function testSuperAdminIsToldAboutItsPrivileges(): void
    {
        $profile = $this->profile('identified', [['id' => 1, 'name' => 'Controle', 'link' => 'owner']], true) + ['super_admin' => true];

        self::assertStringContainsString('SUPER ADMIN', McpChatContact::describe($profile, true, true));
        self::assertStringNotContainsString('SUPER ADMIN', McpChatContact::describe($this->profile('identified', [], true), true, true));
    }

    public function testIdentifiedContactByEmailGetsNoData(): void
    {
        $profile = $this->profile('identified', [['id' => 7, 'name' => 'Alemac', 'link' => 'owner']], true);
        $text = McpChatContact::describe($profile, false, false);

        self::assertStringContainsString('não é verificado', $text);
        self::assertStringNotContainsString('query_business_data', $text);
    }

    public function testTicketOpenedInTheAppIsAnAuthenticatedChannel(): void
    {
        self::assertTrue(McpChatContact::appChannel($this->task(['via:app'])));
        self::assertTrue(McpChatContact::appChannel($this->task(['via:ai'])));
        self::assertFalse(McpChatContact::appChannel($this->task(['5511999990000', 'conn:1'])));
        self::assertFalse(McpChatContact::appChannel($this->task([])));
    }

    /** Lave-Go ticket 1: a logged-in customer asked in the app and the AI asked for CNPJ / e-mail again. */
    public function testLoggedInAppContactIsNeverAskedForRegisteredData(): void
    {
        $profile = $this->profile('identified', [['id' => 7, 'name' => 'Alemac', 'link' => 'franchisee']], true);
        $text = McpChatContact::describe($profile, false, false, null, true);

        self::assertStringContainsString('Situação: IDENTIFICADO', $text);
        self::assertStringContainsString('Alemac (company_id 7, franchisee)', $text);
        self::assertStringContainsString('NÃO é primeiro contato', $text);
        self::assertStringContainsString('Nunca peça', $text);
        self::assertStringNotContainsString('não é verificado', $text);
        self::assertStringNotContainsString('NÃO IDENTIFICADO', $text);
    }

    public function testLoginInTheAppIdentifiesEvenWithoutALinkedCompany(): void
    {
        $profile = $this->profile('pre_registered', [], true);

        self::assertStringContainsString('Situação: IDENTIFICADO', McpChatContact::describe($profile, false, false, null, true));
        self::assertStringContainsString('PRÉ-CADASTRADO', McpChatContact::describe($profile, false, false));
    }

    public function testRegisterSavesOwnDataAndNeverLinksTheCompany(): void
    {
        $client = $this->client();
        $client->expects(self::once())->method('setName')->with('Maria Souza');
        $people = $this->createMock(PeopleService::class);
        $people->method('getEmail')->willReturn(null);
        $people->expects(self::once())->method('addEmail')->with($client, 'maria@exemplo.com');
        $company = $this->people(50, 'Alemac Ltda');
        $people->method('getDocument')->willReturn($this->document($company));
        $people->expects(self::never())->method('addDocument');

        $result = $this->contact($people)->register($this->task(['5511999990000'], $client), [
            'name' => ' Maria   Souza ',
            'email' => 'Maria@Exemplo.com',
            'company' => 'Alemac',
            'document' => '12.345.678/0001-90',
        ]);

        self::assertSame(['name', 'email'], $result['saved']);
        self::assertStringContainsString('CNPJ: 12345678000190 — empresa cadastrada: Alemac Ltda (#50)', implode('|', $result['notes']));
        self::assertContains('Empresa: Alemac', $result['notes']);
    }

    public function testRegisterNeverTakesAnEmailOfAnotherPerson(): void
    {
        $people = $this->createMock(PeopleService::class);
        $people->method('getEmail')->willReturn($this->email($this->people(99, 'Outra Pessoa')));
        $people->expects(self::never())->method('addEmail');

        $result = $this->contact($people)->register($this->task(['5511999990000'], $this->client()), ['email' => 'x@exemplo.com']);

        self::assertSame([], $result['saved']);
        self::assertStringContainsString('JÁ É de outro cadastro: Outra Pessoa (#99)', $result['notes'][0]);
    }

    public function testRegisterRejectsInvalidData(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->contact($this->createStub(PeopleService::class))
            ->register($this->task(['5511999990000'], $this->client()), ['document' => '123']);
    }

    private function contact(PeopleService $people): McpChatContact
    {
        $roles = $this->createStub(PeopleRoleService::class);
        $roles->method('getAccessibleLinksForPeople')->willReturn([]);

        return new McpChatContact($this->createStub(EntityManagerInterface::class), $roles, $people);
    }

    /** @param list<string> $announce */
    private function task(array $announce, ?People $client = null): Task
    {
        $task = $this->createStub(Task::class);
        $task->method('getAnnounce')->willReturn($announce);
        $task->method('getClient')->willReturn($client);

        return $task;
    }

    private function client(): People
    {
        $client = $this->createMock(People::class);
        $client->method('getId')->willReturn(10);
        $client->method('getName')->willReturn('Maria');
        $client->method('getEmail')->willReturn([]);
        $client->method('getPhone')->willReturn([]);
        $client->method('getDocument')->willReturn([]);
        $client->method('getUser')->willReturn([]);

        return $client;
    }

    private function people(int $id, string $name): People
    {
        $p = $this->createStub(People::class);
        $p->method('getId')->willReturn($id);
        $p->method('getName')->willReturn($name);

        return $p;
    }

    private function email(People $owner): Email
    {
        $e = $this->createStub(Email::class);
        $e->method('getPeople')->willReturn($owner);

        return $e;
    }

    private function document(People $owner): Document
    {
        $d = $this->createStub(Document::class);
        $d->method('getPeople')->willReturn($owner);

        return $d;
    }

    /** @return array<string, mixed> */
    private function profile(string $status, array $companies = [], bool $login = false): array
    {
        return [
            'id' => 10,
            'name' => 'Maria',
            'status' => $status,
            'has_login' => $login,
            'emails' => [],
            'phones' => ['+55 11 999990000'],
            'documents' => [],
            'companies' => $companies,
        ];
    }
}
