<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Service\McpChatInstructions;
use ControleOnline\Service\McpChatPrompts;
use ControleOnline\Service\McpChatToolbox;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

/** Instructions of the AI, editable per company in the configs table (app-community#1771). */
final class McpChatInstructionsTest extends TestCase
{
    public function testEveryInstructionIsListedWithItsDefault(): void
    {
        $items = (new McpChatInstructions($this->em(null)))->forUi($this->company());

        self::assertSame(array_keys(McpChatInstructions::defaults()), array_column($items, 'key'));
        foreach ($items as $item) {
            self::assertSame($item['default'], $item['text']);
            self::assertFalse($item['customized']);
            self::assertNotSame('', $item['label']);
        }
    }

    public function testCustomerInstructionClosesOnConfirmationAndSeparatesSubjects(): void
    {
        // api-platform-mcp#214: the customer confirms -> resolve_ticket; same subject
        // stays/reopens, a new subject becomes its own request; never close on doubt.
        $customer = McpChatInstructions::defaults()['customer'];

        self::assertStringContainsString('resolve_ticket', $customer);
        self::assertStringContainsString('confirmar claramente que resolveu', $customer);
        self::assertStringContainsString('Nunca encerre sem confirmação clara', $customer);
        self::assertStringContainsString('find_requests', $customer);
        self::assertStringContainsString('open_separate_request', $customer);
        self::assertStringContainsString('mesmo assunto continua no mesmo chamado reaberto', $customer);
        self::assertStringContainsString('assunto novo vira chamado novo', $customer);
    }

    public function testCompanyTextWinsAndEmptyRestoresTheDefault(): void
    {
        $row = new Config();
        $row->setConfigValue(json_encode(['goal.support' => 'Resolva tudo sozinho.', 'web' => 'Outro texto']));
        $instructions = new McpChatInstructions($this->em($row));

        $texts = $instructions->texts($this->company());
        self::assertSame('Resolva tudo sozinho.', $texts['goal.support']);
        self::assertSame(McpChatInstructions::defaults()['goal.ia'], $texts['goal.ia']);

        $items = $instructions->save($this->company(), [
            'goal.support' => '',
            'web' => McpChatInstructions::defaults()['web'],
            'assign' => "Linha 1\r\nLinha 2",
            'nao.existe' => 'ignorado',
        ]);
        $stored = json_decode((string) $row->getConfigValue(), true);
        self::assertSame(['assign' => "Linha 1\nLinha 2"], $stored);
        self::assertTrue(array_column($items, 'customized', 'key')['assign']);
        self::assertFalse(array_column($items, 'customized', 'key')['goal.support']);
    }

    public function testCustomerPromptUsesTheCompanyTextsAndFillsTheMarkers(): void
    {
        $row = new Config();
        $row->setConfigValue(json_encode([
            'customer' => 'Sou {nome_ia}. Atenda {cliente} em nome de {empresa}. {objetivo}',
            'goal.support' => 'Objetivo próprio do suporte.',
        ]));
        $company = $this->company();
        $client = $this->createStub(People::class);
        $client->method('getName')->willReturn('Maria');
        $task = $this->createStub(Task::class);
        $task->method('getProvider')->willReturn($company);
        $task->method('getClient')->willReturn($client);
        $task->method('getType')->willReturn('support');

        $prompt = (new McpChatPrompts(new McpChatInstructions($this->em($row))))
            ->system(McpChatToolbox::CHANNEL_CUSTOMER, 'customer', $company, $task, 'Seja gentil.', 'Contato (people_id 7): Maria.', 'Tião');

        self::assertStringStartsWith('Sou Tião. Atenda Maria em nome de Controle (company_id 1). Objetivo próprio do suporte.', $prompt);
        self::assertStringContainsString("\nContato (people_id 7): Maria.", $prompt);
        self::assertStringEndsWith("Instruções da empresa:\nSeja gentil.", $prompt);
    }

    private function company(): People
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn(1);
        $company->method('getName')->willReturn('Controle');

        return $company;
    }

    private function em(?Config $row): EntityManagerInterface
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($row);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        return $em;
    }
}
