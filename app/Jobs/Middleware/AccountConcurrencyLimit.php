<?php

namespace App\Jobs\Middleware;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * At most N jobs of the same account talk to the upstream at once.
 * Uses N cache locks ("slots"); with Redis these are shared by all workers.
 * The lock TTL is longer than the job timeout, so a crashed worker's slot
 * frees itself.
 */
final class AccountConcurrencyLimit
{
    public function __construct(private readonly int $slots, private readonly int $ttlSeconds)
    {
    }

    public function handle(object $job, Closure $next): void
    {
        foreach (range(1, max(1, $this->slots)) as $slot) {
            $lock = Cache::lock("account-slot:{$job->accountId}:{$slot}", $this->ttlSeconds);

            if ($lock->get()) {
                try {
                    $next($job);
                } finally {
                    $lock->release();
                }

                return;
            }
        }

        $delay = random_int(1, 3);
        Log::info('profile.refresh.deferred_concurrency', $job->logContext() + ['delay_s' => $delay]);
        $job->release($delay);
    }
}
