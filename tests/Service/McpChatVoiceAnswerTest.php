<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\File;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Service\McpChatLlmClient;
use ControleOnline\Service\McpChatPrompts;
use ControleOnline\Service\McpChatProviderConfig;
use ControleOnline\Service\McpChatService;
use ControleOnline\Service\McpChatTickets;
use ControleOnline\Service\McpChatToolbox;
use ControleOnline\Service\McpChatVoice;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

/** The AI answer to the customer goes with the audio when the company's AI voice asks for it (api-whisper#19). */
final class McpChatVoiceAnswerTest extends TestCase
{
    public function testTheAnswerCarriesTheAudioAndTheVoicePrompt(): void
    {
        $audio = new File();
        $voice = $this->createMock(McpChatVoice::class);
        $voice->method('wantsAudio')->willReturn(true);
        $voice->method('prompt')->willReturn("\n\nVOZ: fale devagar");
        $voice->expects(self::once())->method('audio')->with(self::anything(), 'Seu pedido chega amanhã.')->willReturn('OggS-audio');
        $voice->expects(self::once())->method('store')->with(self::anything(), 'OggS-audio')->willReturn($audio);

        [$answer, $system] = $this->answer($voice);

        self::assertSame($audio, $answer->getFile());
        self::assertSame('Seu pedido chega amanhã.', $answer->getBody());
        self::assertSame('public', $answer->getVisibility());
        self::assertStringEndsWith('VOZ: fale devagar', $system);
    }

    public function testWithoutAudioTheAnswerIsText(): void
    {
        $voice = $this->createMock(McpChatVoice::class);
        $voice->method('wantsAudio')->willReturn(false);
        $voice->expects(self::never())->method('audio');

        [$answer, $system] = $this->answer($voice);

        self::assertNull($answer->getFile());
        self::assertStringNotContainsString('VOZ', $system);
    }

    /** @return array{0: TaskInteration, 1: string} the AI answer and the system prompt used */
    private function answer(McpChatVoice $voice): array
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn(1);
        $company->method('getName')->willReturn('Loja');
        $task = new Task();
        $task->setType('ia-customer');
        $task->setProvider($company);
        $task->setAiAgent('auto');
        $task->setAnnounce(['via:app']);
        $message = new TaskInteration();
        $message->setStatus('pending');

        $persisted = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(function (string $class) use ($company, $task, $message) {
            $repository = $this->createStub(EntityRepository::class);
            $repository->method('find')->willReturn(match ($class) {
                People::class => $company,
                Task::class => $task,
                TaskInteration::class => $message,
                default => null,
            });
            $repository->method('findBy')->willReturn([]);

            return $repository;
        });
        $em->method('getConnection')->willReturn($this->createStub(Connection::class));
        $em->method('persist')->willReturnCallback(function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });

        $providers = $this->createStub(McpChatProviderConfig::class);
        $providers->method('candidates')->willReturn([['claude', ['system_prompt' => '']]]);
        $system = '';
        $llm = $this->createStub(McpChatLlmClient::class);
        $llm->method('run')->willReturnCallback(function (string $p, array $c, string $s) use (&$system): string {
            $system = $s;

            return 'Seu pedido chega amanhã.';
        });
        $toolbox = $this->createStub(McpChatToolbox::class);
        $toolbox->method('executor')->willReturn(static fn (): string => '');
        $toolbox->method('definitions')->willReturn([]);

        $service = new McpChatService(
            $em,
            $this->createStub(Security::class),
            $providers,
            $llm,
            $toolbox,
            new McpChatPrompts(),
            $this->createStub(McpChatTickets::class),
            voice: $voice,
        );
        $service->processQueuedChat(['task_id' => 56, 'interaction_id' => 342, 'company_id' => 1]);

        $answers = array_values(array_filter($persisted, static fn (object $e): bool => $e instanceof TaskInteration && $e !== $message));
        self::assertCount(1, $answers, 'one answer');
        self::assertSame('done', $message->getStatus());

        return [$answers[0], $system];
    }
}
