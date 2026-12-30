<?php

namespace DreamFactory\Core\Statistics;

/**
 * Time and byte allowance for one flush or rollup run. A run checks it between units of work (segments, batches,
 * days) and stops when it is spent; the remaining work is picked up by the next trigger.
 */
final class Budget
{
    private float $deadline;

    public int $bytes = 0;

    public function __construct(
        public readonly int $ms = 0,
        public readonly int $maxBytes = 0,
        public readonly int $maxSegments = 0,
        public readonly int $maxRows = 0
    ) {
        $this->deadline = $ms > 0 ? microtime(true) + $ms / 1000 : INF;
    }

    /** No limits (console commands). */
    public static function unlimited(): self
    {
        return new self();
    }

    public function timeLeft(): bool
    {
        return microtime(true) < $this->deadline;
    }

    public function bytesLeft(): bool
    {
        return $this->maxBytes <= 0 || $this->bytes < $this->maxBytes;
    }

    public function spent(): bool
    {
        return !$this->timeLeft() || !$this->bytesLeft();
    }

    /** Seconds until the deadline, to the microsecond (INF when unlimited). */
    public function remaining(): float
    {
        return is_infinite($this->deadline) ? INF : max(0.0, $this->deadline - microtime(true));
    }

    /** Seconds until the deadline (PHP_INT_MAX when unlimited). */
    public function secondsLeft(): int
    {
        return is_infinite($this->deadline) ? PHP_INT_MAX : max(0, (int)ceil($this->deadline - microtime(true)));
    }
}
