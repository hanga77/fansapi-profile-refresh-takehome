<?php

namespace App\Jobs;

use App\Jobs\Middleware\AccountConcurrencyLimit;
use App\Jobs\Middleware\AccountCooldown;
use App\Models\Profile;
use App\Services\AttemptLog;
use App\Services\ProfileRefresher;
use App\Upstream\FailureKind;
use App\Upstream\RetryPolicy;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Fixed refresh job. One "run" = one dispatch, possibly several upstream attempts.
 */
class RefreshProfile implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Unlimited releases; the run ends via retryUntil() or RetryPolicy. */
    public int $tries = 0;

    /** Unexpected exceptions (bugs, DB down) stop the run after 3. */
    public int $maxExceptions = 3;

    public int $timeout;

    public bool $failOnTimeout = true;

    /** Unique while queued: a second dispatch for the same profile is dropped. */
    public int $uniqueFor = 3600;

    public string $runId;

    public int $queuedAtMs;

    public function __construct(public int $profileId, public int $accountId)
    {
        $this->runId = (string) Str::uuid();
        $this->queuedAtMs = (int) floor(microtime(true) * 1000);
        $this->timeout = (int) config('fansapi.job.timeout', 30);
        $this->onQueue('refresh');
    }

    public function uniqueId(): string
    {
        return (string) $this->profileId;
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours((int) config('fansapi.job.retry_until_hours', 6));
    }

    public function middleware(): array
    {
        $lockTtl = $this->timeout + 15;

        return [
            // Never two workers on the same profile, even if a job is duplicated.
            (new WithoutOverlapping("profile:{$this->profileId}"))->releaseAfter(5)->expireAfter($lockTtl),
            new AccountCooldown(),
            new AccountConcurrencyLimit((int) config('fansapi.isolation.per_account_concurrency', 2), $lockTtl),
        ];
    }

    public function handle(ProfileRefresher $refresher, AttemptLog $attempts, RetryPolicy $policy): void
    {
        $profile = Profile::with('account')->find($this->profileId);
        if (! $profile) {
            Log::warning('profile.refresh.missing_profile', $this->logContext());

            return;
        }

        $attempt = $attempts->attemptsForRun($this->runId) + 1;
        $context = $this->logContext() + [
            'attempt' => $attempt,
            'queue_wait_ms' => max(0, (int) floor(microtime(true) * 1000) - $this->queuedAtMs),
        ];
        Log::info('profile.refresh.attempt', $context);

        [$outcome, $response] = $refresher->attempt($profile);
        $attempts->record($context, $outcome, $response->durationMs, 'fixed');

        if ($outcome->isSuccess()) {
            $this->clearPending();
            Log::info('profile.refresh.'.$outcome->status, $context + ['revision' => $outcome->revision]);

            return;
        }

        $kind = $outcome->kind;
        $delay = $policy->delaySeconds($kind, $attempt, $outcome->retryAfter);

        if ($kind === FailureKind::RateLimited) {
            // Cool the whole account down so its other jobs stop hitting the upstream.
            AccountCooldown::start($this->accountId, $delay);
        }

        if ($policy->shouldRetry($kind, $attempt)) {
            Log::warning('profile.refresh.retry', $context + [
                'kind' => $kind->value, 'http_status' => $outcome->httpStatus, 'delay_s' => $delay,
            ]);
            $this->release($delay);

            return;
        }

        Log::error('profile.refresh.gave_up', $context + [
            'kind' => $kind->value, 'http_status' => $outcome->httpStatus, 'detail' => $outcome->detail,
        ]);
        $this->fail(new RuntimeException("Refresh gave up after {$attempt} attempt(s): {$kind->value}"));
    }

    /** Called on give-up, timeout or too many exceptions. Old data stays as it is. */
    public function failed(?Throwable $e): void
    {
        DB::table('profiles')->where('id', $this->profileId)->update([
            'refresh_pending_since' => null,
            'next_refresh_at' => now()->addMinutes((int) config('fansapi.refresh.failure_retry_minutes', 60)),
            'updated_at' => now(),
        ]);

        Log::error('profile.refresh.failed', $this->logContext() + ['error' => $e?->getMessage()]);
    }

    public function logContext(): array
    {
        return [
            'account_id' => $this->accountId,
            'profile_id' => $this->profileId,
            'run_id' => $this->runId,
            'job_id' => $this->job?->getJobId(),
            // Cumulative peak of this worker process, not just this job.
            // Horizon recycles workers (maxJobs/maxTime), so the last value
            // logged before a worker exits is that worker's peak for the run.
            'memory_peak_mb' => round(memory_get_peak_usage(true) / 1_048_576, 1),
        ];
    }

    private function clearPending(): void
    {
        DB::table('profiles')->where('id', $this->profileId)->update(['refresh_pending_since' => null]);
    }
}
