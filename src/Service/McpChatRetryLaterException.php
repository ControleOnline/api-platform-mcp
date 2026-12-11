<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * Thrown to the integration queue so it runs the McpChat job again with a growing delay
 * (the AI was unavailable and no tool ran, so the retry has no side effects).
 */
final class McpChatRetryLaterException extends \RuntimeException
{
}
