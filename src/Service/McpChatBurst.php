<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * One answer per burst of customer messages (app-community#1797). Every customer message queues an AI
 * job; answering each one made the AI reply message by message and, once the conversation already
 * ended with its own answer, invent fillers ("estou por aqui"). Rules, for the job of message T:
 * - a newer customer message exists: skip (its own job answers everything together);
 * - the AI / the company already answered after T: skip;
 * - the customer is still sending (last message < QUIET_SECONDS old) or an audio is still being
 *   transcribed: wait, up to MAX_WAIT_SECONDS after T;
 * - otherwise answer, reading the whole conversation.
 */
final class McpChatBurst
{
    public const QUIET_SECONDS = 10;
    public const MAX_WAIT_SECONDS = 40;
    public const ANSWER = 'answer';
    public const SKIP = 'skip';

    /**
     * @param list<array{id: int, author: int, public: bool, audio: bool, body: string, at: int}> $rows oldest first
     * @param list<int> $assistantIds the company and its AI people
     * @return string|int ANSWER, SKIP or the seconds to wait before deciding again
     */
    public static function decide(array $rows, int $triggerId, int $clientId, array $assistantIds, int $now): string|int
    {
        $trigger = null;
        foreach ($rows as $row) {
            if ($row['id'] === $triggerId) {
                $trigger = $row;
            }
        }
        if ($trigger === null || $clientId <= 0) {
            return self::ANSWER;
        }
        $lastClientAt = $trigger['at'];
        $pendingAudio = false;
        foreach ($rows as $row) {
            if (!$row['public']) {
                continue;
            }
            if ($row['id'] > $triggerId && $row['author'] === $clientId) {
                return self::SKIP;
            }
            if ($row['id'] > $triggerId && in_array($row['author'], $assistantIds, true)) {
                return self::SKIP;
            }
            if ($row['author'] === $clientId) {
                $lastClientAt = max($lastClientAt, $row['at']);
                $body = trim($row['body']);
                // Not transcribed yet: empty, "[audio]" or the attachment placeholder ("Anexo...").
                $pendingAudio = $pendingAudio || ($row['audio'] && ($body === '' || str_starts_with($body, '[audio]') || str_starts_with($body, 'Anexo')));
            }
        }
        $deadline = $trigger['at'] + self::MAX_WAIT_SECONDS;
        if ($now >= $deadline) {
            return self::ANSWER;
        }
        if ($pendingAudio) {
            return min(5, $deadline - $now);
        }
        $quietAt = $lastClientAt + self::QUIET_SECONDS;

        return $now < $quietAt ? min($quietAt - $now, $deadline - $now) : self::ANSWER;
    }
}
