<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\McpChatTenantBridge;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** Queries about a company with its own tenant run there, as the contact's user (app-community#1784). */
final class McpChatTenantBridgeTest extends TestCase
{
    public function testSendsTheContactIdentityAndCompanyDocumentToTheTenantCall(): void
    {
        $sent = null;
        $bridge = new McpChatTenantBridge($this->em(), '', function (array $input) use (&$sent) {
            $sent = $input;

            return ['ok' => true, 'text' => '{"total": 10}'];
        });

        $result = $bridge->call('app.gyros.test', $this->contact(), 3, 'query_business_data', ['dataset' => 'sales', 'company_id' => 3]);

        self::assertStringContainsString('{"total": 10}', $result);
        self::assertStringContainsString('app.gyros.test', $result);
        self::assertSame('45873818000157', $sent['company_document']);
        self::assertSame(['luiz@example.test'], $sent['emails']);
        self::assertSame(['12345678901'], $sent['documents']);
        self::assertSame('query_business_data', $sent['tool']);
    }

    public function testOnlyReadToolsAndTenantErrorsAreReported(): void
    {
        $bridge = new McpChatTenantBridge($this->em(), '', fn () => ['ok' => false, 'error' => 'This contact has no login in the company\'s own system.']);

        try {
            $bridge->call('app.gyros.test', $this->contact(), 3, 'write_business_data', []);
            self::fail('write tool accepted');
        } catch (\InvalidArgumentException) {
        }
        $this->expectExceptionMessage('no login');
        $bridge->call('app.gyros.test', $this->contact(), 3, 'query_business_data', []);
    }

    private function em(): EntityManagerInterface
    {
        $db = $this->createStub(Connection::class);
        $db->method('fetchFirstColumn')->willReturnCallback(fn (string $sql, array $p) => match (true) {
            str_contains($sql, 'FROM document') && $p === [3] => ['45.873.818/0001-57'],
            str_contains($sql, 'FROM email') => ['Luiz@Example.test'],
            str_contains($sql, 'FROM document') => ['123.456.789-01'],
            default => ['11999998888'],
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);

        return $em;
    }

    private function contact(): People
    {
        $contact = $this->createStub(People::class);
        $contact->method('getId')->willReturn(7);

        return $contact;
    }
}
