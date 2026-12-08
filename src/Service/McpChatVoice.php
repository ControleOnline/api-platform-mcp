<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\File;
use ControleOnline\Entity\Module;
use ControleOnline\Entity\People;
use ControleOnline\Entity\TaskInteration;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * The company AI answering in audio (api-whisper#19), configured in the MANAGER (configs.config_key = ai-voice):
 * - mode: never | audio (only when the customer sent a voice message) | always;
 * - voice, speed and pause between sentences: applied by api-whisper (local Piper voice);
 * - cadence and personality of the speech: free texts given to the AI, which writes the answer to be spoken.
 */
class McpChatVoice
{
    public const CONFIG_KEY = 'ai-voice';
    public const MODES = ['never', 'audio', 'always'];
    private const MAX_TEXT = 1000;
    /** Longer answers go as text (api-whisper cuts the spoken text at TTS_MAX_CHARS = 2000). */
    private const MAX_SPOKEN = 1500;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SpeechSynthesisService $speech,
        private readonly ?AudioTranscriptionService $transcription = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** @return array{mode: string, voice: string, speed: float, pause: float, cadence: string, personality: string} */
    public function load(People $company): array
    {
        $row = $this->findRow($company);
        $raw = $row !== null ? json_decode((string) $row->getConfigValue(), true) : null;

        return self::normalize(is_array($raw) ? $raw : []);
    }

    /** @return array<string, mixed> the saved settings, the installed voices and whether speech is available */
    public function forUi(People $company): array
    {
        $voices = ['voices' => [], 'default' => null];
        $error = null;
        try {
            $voices = $this->speech->voices();
        } catch (\Throwable $e) {
            $error = 'Vozes indisponíveis no momento.';
            $this->logger?->warning('AI voice: voices unavailable: ' . $e->getMessage());
        }

        return [
            'company_id' => (int) $company->getId(),
            'config' => $this->load($company),
            'available' => $this->speech->isEnabled(),
            'voices' => $voices['voices'],
            'default_voice' => $voices['default'],
            'error' => $error,
        ];
    }

    /** @param array<string, mixed> $input */
    public function save(People $company, array $input): array
    {
        $config = self::normalize($input);
        $row = $this->findRow($company);
        if ($row === null) {
            $row = new Config();
            $row->setPeople($company);
            $row->setConfigKey(self::CONFIG_KEY);
            $row->setVisibility('private');
            $row->setModule($this->module());
            $this->em->persist($row);
        }
        $row->setConfigValue((string) json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->em->flush();

        return $config;
    }

    /**
     * A sample of the voice with the settings being edited (not saved yet).
     *
     * @param array<string, mixed> $input
     * @return array{audio: string, mime: string}
     */
    public function preview(People $company, array $input): array
    {
        $config = self::normalize($input);
        $text = trim((string) ($input['text'] ?? ''));
        if ($text === '') {
            $text = 'Olá! Aqui é o atendimento da ' . ($company->getAlias() ?: $company->getName())
                . '. É assim que vou responder os seus clientes por áudio. Posso ajudar em mais alguma coisa?';
        }
        $audio = $this->speech->speak(mb_substr($text, 0, 300), $config['voice'], $config['speed'], $config['pause']);

        return ['audio' => base64_encode($audio), 'mime' => 'audio/ogg'];
    }

    /** Whether this answer goes in audio: "always", or "audio" and the customer's message is a voice message. */
    public function wantsAudio(People $company, ?TaskInteration $trigger): bool
    {
        if (!$this->speech->isEnabled()) {
            return false;
        }

        return match ($this->load($company)['mode']) {
            'always' => true,
            'audio' => $this->isVoiceMessage($trigger),
            default => false,
        };
    }

    /** Added to the system prompt when the answer will be spoken. */
    public function prompt(People $company): string
    {
        $config = $this->load($company);
        $lines = [
            'Esta resposta será enviada ao cliente como mensagem de voz: escreva como se estivesse falando, com frases curtas e naturais, '
            . 'sem listas, tabelas, emojis, markdown ou links (quando precisar de um link, diga que vai enviar por escrito).',
        ];
        if ($config['personality'] !== '') {
            $lines[] = 'Personalidade da sua fala: ' . $config['personality'];
        }
        if ($config['cadence'] !== '') {
            $lines[] = 'Cadência da fala: ' . $config['cadence'];
        }

        return "\n\n" . implode("\n", $lines);
    }

    /**
     * The answer spoken (OGG/Opus bytes), or null: the answer then goes as text. Answers with links stay written
     * (a link must be clickable), long ones too (the audio would be cut), and a synthesis failure never blocks
     * the answer.
     */
    public function audio(People $company, string $text): ?string
    {
        if (trim($text) === '' || mb_strlen($text) > self::MAX_SPOKEN || preg_match('~https?://~i', $text)) {
            return null;
        }
        $config = $this->load($company);
        try {
            return $this->speech->speak($text, $config['voice'], $config['speed'], $config['pause']);
        } catch (\Throwable $e) {
            $this->logger?->warning('AI voice: synthesis failed, answering in text: ' . $e->getMessage(), ['company' => $company->getId()]);

            return null;
        }
    }

    /** The audio stored as the company's "ai-voice" file, or null when it cannot be stored. */
    public function store(People $company, string $audio): ?File
    {
        try {
            return $this->speech->storeAudio($company, $audio);
        } catch (\Throwable $e) {
            $this->logger?->warning('AI voice: audio not stored, answering in text: ' . $e->getMessage(), ['company' => $company->getId()]);

            return null;
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{mode: string, voice: string, speed: float, pause: float, cadence: string, personality: string}
     */
    public static function normalize(array $input): array
    {
        $mode = (string) ($input['mode'] ?? 'never');

        return [
            'mode' => in_array($mode, self::MODES, true) ? $mode : 'never',
            'voice' => preg_match('/^[A-Za-z0-9_.-]{1,100}$/', (string) ($input['voice'] ?? '')) ? (string) $input['voice'] : '',
            'speed' => self::clamp($input['speed'] ?? 1.0, 0.5, 2.0, 1.0),
            'pause' => self::clamp($input['pause'] ?? 0.3, 0.0, 2.0, 0.3),
            'cadence' => mb_substr(trim((string) ($input['cadence'] ?? '')), 0, self::MAX_TEXT),
            'personality' => mb_substr(trim((string) ($input['personality'] ?? '')), 0, self::MAX_TEXT),
        ];
    }

    private static function clamp(mixed $value, float $min, float $max, float $default): float
    {
        if (!is_numeric($value)) {
            return $default;
        }

        return round(max($min, min($max, (float) $value)), 2);
    }

    private function isVoiceMessage(?TaskInteration $trigger): bool
    {
        $file = $trigger?->getFile();
        if (!$file instanceof File) {
            return false;
        }

        return $this->transcription?->isAudio($file) ?? strtolower($file->getFileType()) === 'audio';
    }

    private function findRow(People $company): ?Config
    {
        $row = $this->em->getRepository(Config::class)->findOneBy(['people' => $company, 'configKey' => self::CONFIG_KEY]);

        return $row instanceof Config ? $row : null;
    }

    private function module(): Module
    {
        $repository = $this->em->getRepository(Module::class);
        foreach (['mcp', 'config', 'common'] as $name) {
            $module = $repository->findOneBy(['name' => $name]);
            if ($module instanceof Module) {
                return $module;
            }
        }

        return $repository->findOneBy([], ['id' => 'ASC']) ?? throw new \RuntimeException('No module available for the ai-voice config.');
    }
}
