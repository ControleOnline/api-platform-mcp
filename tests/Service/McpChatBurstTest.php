<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\McpChatBurst;
use PHPUnit\Framework\TestCase;

/** One AI answer per burst of customer messages (app-community#1797). */
final class McpChatBurstTest extends TestCase
{
    private const CLIENT = 7;
    private const AI = [1, 106477];

    private static function row(int $id, int $author, int $at, bool $public = true, bool $audio = false, string $body = 'x'): array
    {
        return ['id' => $id, 'author' => $author, 'public' => $public, 'audio' => $audio, 'body' => $body, 'at' => $at];
    }

    public function testNewerCustomerMessageSkipsOlderJob(): void
    {
        $rows = [self::row(10, self::CLIENT, 100), self::row(11, self::CLIENT, 102)];
        self::assertSame(McpChatBurst::SKIP, McpChatBurst::decide($rows, 10, self::CLIENT, self::AI, 200));
    }

    public function testAlreadyAnsweredSkips(): void
    {
        $rows = [self::row(10, self::CLIENT, 100), self::row(12, 106477, 130)];
        self::assertSame(McpChatBurst::SKIP, McpChatBurst::decide($rows, 10, self::CLIENT, self::AI, 200));
    }

    public function testPrivateNotesDoNotCountAsAnswer(): void
    {
        $rows = [self::row(10, self::CLIENT, 100), self::row(12, 1, 101, public: false)];
        self::assertSame(McpChatBurst::ANSWER, McpChatBurst::decide($rows, 10, self::CLIENT, self::AI, 200));
    }

    public function testWaitsWhileTheCustomerIsStillSending(): void
    {
        $rows = [self::row(10, self::CLIENT, 100)];
        self::assertSame(7, McpChatBurst::decide($rows, 10, self::CLIENT, self::AI, 103));
        self::assertSame(McpChatBurst::ANSWER, McpChatBurst::decide($rows, 10, self::CLIENT, self::AI, 111));
    }

    public function testWaitsForAudioBeingTranscribedButNotForever(): void
    {
        $rows = [self::row(9, self::CLIENT, 90, audio: true, body: ''), self::row(10, self::CLIENT, 100)];
        self::assertSame(5, McpChatBurst::decide($rows, 10, self::CLIENT, self::AI, 120));
        self::assertSame(McpChatBurst::ANSWER, McpChatBurst::decide($rows, 10, self::CLIENT, self::AI, 141));

        $rows[0]['body'] = 'Transcrição do áudio: oi';
        self::assertSame(McpChatBurst::ANSWER, McpChatBurst::decide($rows, 10, self::CLIENT, self::AI, 120));
    }
}
