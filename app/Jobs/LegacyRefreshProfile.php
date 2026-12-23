<?php

namespace App\Jobs;

use App\Models\Profile;
use App\Services\AttemptLog;
use App\Services\RefreshOutcome;
use App\Upstream\UpstreamClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * THE ORIGINAL, BROKEN HANDLER. Kept only to reproduce the incident.
 * Run it with FANSAPI_HANDLER=legacy. Do not use in production.
 *
 * Bugs, on purpose:
 *  1. reads likes from the top level only and defaults a missing value to 0;
 *  2. marks every response as a successful refresh (even 429/500);
 *  3. waits for rate limits by sleeping inside the worker, so one throttled
 *     account holds workers that other accounts need;
 *  4. ignores revision ordering.
 */
class LegacyRefreshProfile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public string $runId;

    public int $queuedAtMs;

    public function __construct(public int $profileId, public int $accountId)
    {
        $this->runId = (string) Str::uuid();
        $this->queuedAtMs = (int) floor(microtime(true) * 1000);
        $this->onQueue('refresh');
    }

    public function handle(UpstreamClient $client, AttemptLog $attempts): void
    {
        $profile = Profile::with('account')->findOrFail($this->profileId);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $context = [
                'profile_id' => $this->profileId,
                'account_id' => $this->accountId,
                'run_id' => $this->runId,
                'attempt' => $attempt,
                'queue_wait_ms' => max(0, (int) floor(microtime(true) * 1000) - $this->queuedAtMs),
            ];

            $response = $client->fetch($profile);

            if ($response->status === 429 && $attempt < 3) {
                $attempts->record($context, RefreshOutcome::failed(\App\Upstream\FailureKind::RateLimited, 429, 'legacy sleeps'), $response->durationMs, 'legacy');
                sleep(2); // blocks this worker
                continue;
            }

            $data = json_decode($response->body, true) ?: [];
            $likes = $data['likes'] ?? 0;                     // bug 1
            $revision = $data['revision'] ?? $profile->revision;

            DB::table('profiles')->where('id', $profile->id)->update([
                'likes' => $likes,
                'revision' => $revision,                       // bug 4
                'last_attempt_at' => now(),
                'last_attempt_outcome' => 'applied',
                'last_success_at' => now(),                    // bug 2
                'refresh_pending_since' => null,
                'updated_at' => now(),
            ]);

            $attempts->record($context, RefreshOutcome::applied((int) $revision, $response->status), $response->durationMs, 'legacy');
            Log::info('legacy.refresh.success', $context + ['http_status' => $response->status, 'likes' => $likes]);

            return;
        }
    }
}
