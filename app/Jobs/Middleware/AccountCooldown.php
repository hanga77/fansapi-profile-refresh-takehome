<?php

namespace App\Jobs\Middleware;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * If the upstream recently rate-limited this account, put the job back
 * without calling the upstream. The worker is free again in milliseconds,
 * so one throttled account cannot hold workers that others need.
 */
final class AccountCooldown
{
    public static function key(int $accountId): string
    {
        return "account-cooldown:{$accountId}";
    }

    public static function start(int $accountId, int $seconds): void
    {
        $until = time() + $seconds;
        // Only extend, never shorten, an existing cooldown.
        $current = (int) Cache::get(self::key($accountId), 0);
        if ($until > $current) {
            Cache::put(self::key($accountId), $until, $seconds + 5);
        }
    }

    public function handle(object $job, Closure $next): void
    {
        $until = (int) Cache::get(self::key($job->accountId), 0);
        $wait = $until - time();

        if ($wait > 0) {
            $delay = $wait + random_int(0, 2);
            Log::info('profile.refresh.deferred_cooldown', $job->logContext() + ['delay_s' => $delay]);
            $job->release($delay);

            return;
        }

        $next($job);
    }
}
