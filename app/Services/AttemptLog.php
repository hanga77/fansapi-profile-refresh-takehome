<?php

namespace App\Services;

use App\Models\RefreshAttempt;
use Illuminate\Support\Facades\Cache;

/** Writes one row per real upstream call. Used for metrics and attempt limits. */
final class AttemptLog
{
    public function record(array $context, RefreshOutcome $outcome, int $durationMs, string $handler): void
    {
        RefreshAttempt::create([
            'profile_id' => $context['profile_id'],
            'account_id' => $context['account_id'],
            'run_id' => $context['run_id'],
            'attempt' => $context['attempt'],
            'handler' => $handler,
            'outcome' => $outcome->label(),
            'http_status' => $outcome->httpStatus,
            'revision' => $outcome->revision,
            'detail' => $outcome->detail,
            'duration_ms' => $durationMs,
            'queue_wait_ms' => $context['queue_wait_ms'] ?? 0,
            'workload' => Cache::get('workload:label'),
        ]);
    }

    public function attemptsForRun(string $runId): int
    {
        return RefreshAttempt::where('run_id', $runId)->count();
    }
}
