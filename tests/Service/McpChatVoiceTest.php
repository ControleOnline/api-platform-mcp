<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\File;
use ControleOnline\Entity\People;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Service\McpChatVoice;
use ControleOnline\Service\SpeechSynthesisService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

/** The company AI answering in audio (api-whisper#19). */
final class McpChatVoiceTest extends TestCase
{
    public function testSettingsAreNormalized(): void
    {
        self::assertSame(
            ['mode' => 'never', 'voice' => '', 'speed' => 2.0, 'pause' => 0.0, 'cadence' => 'calma', 'personality' => ''],
            McpChatVoice::normalize(['mode' => 'loud', 'voice' => '../x', 'speed' => 9, 'pause' => -3, 'cadence' => '  calma ']),
        );
        self::assertSame('always', McpChatVoice::normalize(['mode' => 'always'])['mode']);
        self::assertSame(1.0, McpChatVoice::normalize(['speed' => 'abc'])['speed']);
    }

    public function testSaveStoresTheCompanySettings(): void
    {
        $row = new Config();
        $voice = new McpChatVoice($this->em($row), $this->speech(true));

        $saved = $voice->save($this->company(), ['mode' => 'audio', 'voice' => 'pt_BR-cadu-medium', 'speed' => 1.25, 'personality' => 'Simpática']);

        self::assertSame('audio', $saved['mode']);
        self::assertSame($saved, json_decode((string) $row->getConfigValue(), true));
        self::assertSame('pt_BR-cadu-medium', $voice->load($this->company())['voice']);
    }

    public function testModeDecidesWhenToSpeak(): void
    {
        $audio = (new TaskInteration())->setFile((new File())->setFileType('audio')->setExtension('ogg'));
        $text = new TaskInteration();

        $only = new McpChatVoice($this->em($this->row(['mode' => 'audio'])), $this->speech(true));
        self::assertTrue($only->wantsAudio($this->company(), $audio));
        self::assertFalse($only->wantsAudio($this->company(), $text));
        self::assertFalse($only->wantsAudio($this->company(), null));

        $always = new McpChatVoice($this->em($this->row(['mode' => 'always'])), $this->speech(true));
        self::assertTrue($always->wantsAudio($this->company(), $text));

        $never = new McpChatVoice($this->em($this->row(['mode' => 'never'])), $this->speech(true));
        self::assertFalse($never->wantsAudio($this->company(), $audio));

        $off = new McpChatVoice($this->em($this->row(['mode' => 'always'])), $this->speech(false));
        self::assertFalse($off->wantsAudio($this->company(), $audio));
    }

    public function testPromptCarriesPersonalityAndCadence(): void
    {
        $voice = new McpChatVoice($this->em($this->row(['personality' => 'Alegre e acolhedora', 'cadence' => 'Pausada'])), $this->speech(true));

        $prompt = $voice->prompt($this->company());

        self::assertStringContainsString('mensagem de voz', $prompt);
        self::assertStringContainsString('Personalidade da sua fala: Alegre e acolhedora', $prompt);
        self::assertStringContainsString('Cadência da fala: Pausada', $prompt);
    }

    public function testSpeaksWithTheCompanyVoiceAndStoresTheAudio(): void
    {
        $file = new File();
        $speech = $this->speech(true);
        $speech->expects(self::once())->method('speak')
            ->with('Seu pedido chega amanhã.', 'pt_BR-jeff-medium', 0.8, 0.5)
            ->willReturn('OggS-audio');
        $speech->expects(self::once())->method('storeAudio')->with(self::isInstanceOf(People::class), 'OggS-audio')->willReturn($file);
        $voice = new McpChatVoice($this->em($this->row(['voice' => 'pt_BR-jeff-medium', 'speed' => 0.8, 'pause' => 0.5])), $speech);

        self::assertSame('OggS-audio', $voice->audio($this->company(), 'Seu pedido chega amanhã.'));
        self::assertSame($file, $voice->store($this->company(), 'OggS-audio'));
    }

    public function testLinksLongAnswersAndFailuresStayInText(): void
    {
        $speech = $this->speech(true);
        $speech->expects(self::once())->method('speak')->willThrowException(new \RuntimeException('down'));
        $speech->expects(self::once())->method('storeAudio')->willThrowException(new \RuntimeException('db'));
        $voice = new McpChatVoice($this->em($this->row([])), $speech);

        self::assertNull($voice->audio($this->company(), 'Veja https://exemplo.com/pedido'));
        self::assertNull($voice->audio($this->company(), str_repeat('palavra ', 300)));
        self::assertNull($voice->audio($this->company(), 'Seu pedido chega amanhã.'));
        self::assertNull($voice->store($this->company(), 'OggS-audio'));
    }

    public function testPreviewUsesTheSettingsOnScreen(): void
    {
        $speech = $this->speech(true);
        $speech->expects(self::once())->method('speak')
            ->with(self::stringContains('Loja'), 'pt_BR-cadu-medium', 1.5, 0.3)
            ->willReturn('OggS-audio');
        $voice = new McpChatVoice($this->em(null), $speech);

        self::assertSame(
            ['audio' => base64_encode('OggS-audio'), 'mime' => 'audio/ogg'],
            $voice->preview($this->company(), ['voice' => 'pt_BR-cadu-medium', 'speed' => 1.5]),
        );
    }

    /** @param array<string, mixed> $config */
    private function row(array $config): Config
    {
        return (new Config())->setConfigValue((string) json_encode($config));
    }

    private function company(): People
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn(7);
        $company->method('getAlias')->willReturn('Loja');

        return $company;
    }

    private function speech(bool $enabled): SpeechSynthesisService&\PHPUnit\Framework\MockObject\MockObject
    {
        $speech = $this->createMock(SpeechSynthesisService::class);
        $speech->method('isEnabled')->willReturn($enabled);

        return $speech;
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
