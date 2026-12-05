<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\McpHandoffReviewRoutine;
use PHPUnit\Framework\TestCase;

/** Weekly review of the conversations handed to a person (app-community#1818). */
final class McpHandoffReviewRoutineTest extends TestCase
{
    public function testParsesTheAnswerEvenInsideACodeFence(): void
    {
        $review = McpHandoffReviewRoutine::parse("```json\n{\"wiki\":[{\"title\":\"Como emitir NFS-e\",\"action\":\"create\",\"reason\":\"3 clientes\",\"tasks\":[81,82]},{\"title\":\"\"}],\"ai\":[]}\n```");

        self::assertCount(1, $review['wiki']);
        self::assertSame([], $review['ai']);
    }

    public function testAnswerWithoutJsonFails(): void
    {
        $this->expectException(\RuntimeException::class);
        McpHandoffReviewRoutine::parse('Não encontrei nada.');
    }

    public function testIssueBodiesListTheSuggestionsWithTheirTickets(): void
    {
        $wiki = McpHandoffReviewRoutine::wikiBody([['title' => 'Editar contato no CRM', 'action' => 'improve', 'reason' => 'passo a passo confuso', 'tasks' => [90]]], 4);
        $ai = McpHandoffReviewRoutine::aiBody([['title' => 'Não pedir confirmação do que ele já pediu', 'reason' => 'irritou o super admin', 'tasks' => []]], 4);

        self::assertStringContainsString('dos 4 chamados', $wiki);
        self::assertStringContainsString('- [ ] **Melhorar: Editar contato no CRM**: passo a passo confuso (chamados 90)', $wiki);
        self::assertStringContainsString('- [ ] **Não pedir confirmação do que ele já pediu**: irritou o super admin', $ai);
        self::assertStringNotContainsString('(chamados', $ai);
    }

    public function testIsAMaintenanceRoutine(): void
    {
        self::assertContains('ControleOnline\Service\MaintenanceRoutineInterface', class_implements(McpHandoffReviewRoutine::class));
    }
}
