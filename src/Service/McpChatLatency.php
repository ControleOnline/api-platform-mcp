<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * Time spent by one AI answer, stage by stage (api-platform-mcp#206, goal of api-community#518: p50 < 20 s,
 * p95 < 60 s). The clock starts when the customer's message was saved, so the first stage is the time the job
 * waited in the queue; each mark() closes the stage that ran since the previous mark.
 */
final class McpChatLatency
{
    /** Answers slower than this are logged as warnings (the p95 goal). */
    public const SLOW_MS = 60000;

    private float $origin;

    private float $last;

    /** @var array<string, int> stage => ms, in the order they ran */
    private array $stages = [];

    /**
     * @param float $start when the job started (unix seconds)
     * @param float|null $since when the customer's message was saved; null: no queue stage (e.g. /ai without it)
     */
    public function __construct(float $start, ?float $since = null)
    {
        $this->last = $start;
        $this->origin = $since !== null ? min($since, $start) : $start;
        if ($since !== null) {
            $this->stages['queue'] = self::ms($start - $since);
        }
    }

    public function mark(string $stage, ?float $now = null): void
    {
        $now ??= microtime(true);
        $this->stages[$stage] = ($this->stages[$stage] ?? 0) + self::ms($now - $this->last);
        $this->last = $now;
    }

    /** @return array<string, int> stage => ms, plus total_ms from the customer's message to the last mark */
    public function context(): array
    {
        $out = [];
        foreach ($this->stages as $stage => $ms) {
            $out[$stage . '_ms'] = $ms;
        }
        $out['total_ms'] = self::ms($this->last - $this->origin);

        return $out;
    }

    public function isSlow(): bool
    {
        return self::ms($this->last - $this->origin) > self::SLOW_MS;
    }

    private static function ms(float $seconds): int
    {
        return max(0, (int) round($seconds * 1000));
    }
}
