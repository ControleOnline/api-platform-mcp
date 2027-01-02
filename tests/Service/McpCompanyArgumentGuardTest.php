<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\McpCompanyArgumentGuard;
use ControleOnline\Service\McpCompanyScopeProviderInterface;
use PHPUnit\Framework\TestCase;

final class McpCompanyArgumentGuardTest extends TestCase
{
    public function testCompanyIdsInsideScopeProceed(): void
    {
        $scope = $this->scope([11, 22]);

        self::assertNull(McpCompanyArgumentGuard::firstOutsideScope('trello_boards', ['company_id' => 11], $scope));
        self::assertNull(McpCompanyArgumentGuard::firstOutsideScope('x', ['body' => ['provider_id' => '/people/22']], $scope));
        self::assertNull(McpCompanyArgumentGuard::firstOutsideScope('x', ['query' => 'no company'], $scope));
    }

    public function testFirstCompanyOutsideScopeIsReturned(): void
    {
        $scope = $this->scope([11]);

        self::assertSame(1814, McpCompanyArgumentGuard::firstOutsideScope('x', ['company_id' => '1814'], $scope));
        self::assertSame(1814, McpCompanyArgumentGuard::firstOutsideScope(
            'x',
            ['company_id' => 11, 'payload' => ['destination_company_id' => 1814]],
            $scope
        ));
    }

    public function testUnparseableIdAndEmptyScopeFailClosed(): void
    {
        self::assertSame(0, McpCompanyArgumentGuard::firstOutsideScope('x', ['company_id' => 'abc'], $this->scope([11])));
        self::assertSame(11, McpCompanyArgumentGuard::firstOutsideScope('x', ['company_id' => 11], $this->scope([])));
    }

    public function testC3poToolsAndMissingProviderAreNotChecked(): void
    {
        self::assertNull(McpCompanyArgumentGuard::firstOutsideScope('c3po_services', ['company_id' => 1814], $this->scope([11])));
        self::assertNull(McpCompanyArgumentGuard::firstOutsideScope('x', ['company_id' => 1814], null));
    }

    /** @param list<int> $ids */
    private function scope(array $ids): McpCompanyScopeProviderInterface
    {
        return new class ($ids) implements McpCompanyScopeProviderInterface {
            /** @param list<int> $ids */
            public function __construct(private readonly array $ids)
            {
            }

            public function listForCurrentUser(): array
            {
                return array_map(static fn (int $id): array => ['id' => $id, 'name' => 'C' . $id, 'alias' => ''], $this->ids);
            }
        };
    }
}
