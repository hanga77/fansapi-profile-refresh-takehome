<?php

namespace App\Upstream;

/**
 * Per-kind retry limits and delays. "attempt" counts real upstream calls
 * made by one refresh run (1 for the first call).
 */
final class RetryPolicy
{
    /** @var callable(int,int):int */
    private $random;

    public function __construct(
        private readonly array $maxAttempts = [
            'rate_limited' => 8,
            'timeout' => 4,
            'transient' => 5,
            'invalid_payload' => 1,
            'permanent' => 1,
        ],
        private readonly int $rateLimitBase = 5,
        private readonly int $rateLimitCap = 300,
        private readonly int $transientBase = 2,
        private readonly int $transientCap = 60,
        ?callable $random = null,
    ) {
        $this->random = $random ?? static fn (int $min, int $max): int => random_int($min, $max);
    }

    public function shouldRetry(FailureKind $kind, int $attempt): bool
    {
        return $kind->isRetryable() && $attempt < ($this->maxAttempts[$kind->value] ?? 1);
    }

    /**
     * Seconds to wait before the next attempt.
     * 429 without Retry-After uses exponential backoff with jitter, so a
     * burst of throttled jobs does not come back at the same second.
     */
    public function delaySeconds(FailureKind $kind, int $attempt, ?int $retryAfter = null): int
    {
        if ($kind === FailureKind::RateLimited && $retryAfter !== null) {
            // Honour the upstream, plus a little jitter, but never wait forever.
            return min($this->rateLimitCap, $retryAfter + ($this->random)(0, 3));
        }

        [$base, $cap] = $kind === FailureKind::RateLimited
            ? [$this->rateLimitBase, $this->rateLimitCap]
            : [$this->transientBase, $this->transientCap];

        $ceiling = min($cap, $base * (2 ** max(0, $attempt - 1)));
        $floor = max(1, intdiv($ceiling, 2));

        return ($this->random)($floor, $ceiling);
    }
}
