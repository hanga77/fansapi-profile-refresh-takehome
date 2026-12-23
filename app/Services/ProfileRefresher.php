<?php

namespace App\Services;

use App\Models\Profile;
use App\Upstream\FailureKind;
use App\Upstream\InvalidPayload;
use App\Upstream\ProfilePayloadParser;
use App\Upstream\ResponseClassifier;
use App\Upstream\UpstreamClient;
use App\Upstream\UpstreamResponse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * One refresh attempt: call upstream, classify, validate, then write.
 * Stored likes/revision are only ever changed by a valid response whose
 * revision is newer than what we already hold.
 */
final class ProfileRefresher
{
    public function __construct(
        private readonly UpstreamClient $client,
        private readonly ResponseClassifier $classifier,
        private readonly ProfilePayloadParser $parser,
        private readonly RefreshSchedule $schedule,
    ) {
    }

    public function attempt(Profile $profile): array
    {
        $response = $this->client->fetch($profile);

        return [$this->evaluate($profile, $response), $response];
    }

    public function evaluate(Profile $profile, UpstreamResponse $response): RefreshOutcome
    {
        $now = CarbonImmutable::now();
        $kind = $this->classifier->classify($response);

        if ($kind !== null) {
            $outcome = RefreshOutcome::failed(
                $kind,
                $response->status ?: null,
                $this->failureDetail($response),
                $this->classifier->retryAfterSeconds($response),
            );
            $this->recordFailure($profile, $outcome, $now);

            return $outcome;
        }

        try {
            $parsed = $this->parser->parse($response->body);
        } catch (InvalidPayload $e) {
            $outcome = RefreshOutcome::failed(FailureKind::Invalid, $response->status, $e->reason.': '.$e->getMessage());
            $this->recordFailure($profile, $outcome, $now);

            return $outcome;
        }

        // Compare-and-set on revision: concurrent or late responses cannot
        // overwrite newer accepted data, and replays become no-ops.
        $updated = DB::table('profiles')
            ->where('id', $profile->id)
            ->where(fn ($q) => $q->whereNull('revision')->orWhere('revision', '<', $parsed->revision))
            ->update([
                'likes' => $parsed->likes,
                'revision' => $parsed->revision,
                'payload_format' => $parsed->format,
                'last_attempt_at' => $now,
                'last_attempt_outcome' => RefreshOutcome::APPLIED,
                'last_success_at' => $now,
                'consecutive_failures' => 0,
                'next_refresh_at' => $this->schedule->nextRefreshAt($parsed->likes, $now),
                'updated_at' => $now,
            ]);

        if ($updated === 1) {
            return RefreshOutcome::applied($parsed->revision, $response->status);
        }

        $stored = (int) DB::table('profiles')->where('id', $profile->id)->value('revision');
        $outcome = $stored === $parsed->revision
            ? RefreshOutcome::alreadyApplied($parsed->revision)
            : RefreshOutcome::staleIgnored($parsed->revision, $stored);

        // Data untouched; only the attempt is recorded.
        DB::table('profiles')->where('id', $profile->id)->update([
            'last_attempt_at' => $now,
            'last_attempt_outcome' => $outcome->status,
            'updated_at' => $now,
        ]);

        return $outcome;
    }

    private function recordFailure(Profile $profile, RefreshOutcome $outcome, CarbonImmutable $now): void
    {
        // likes, revision and last_success_at are deliberately not touched.
        DB::table('profiles')->where('id', $profile->id)->update([
            'last_attempt_at' => $now,
            'last_attempt_outcome' => $outcome->label(),
            'last_failure_at' => $now,
            'last_failure_kind' => $outcome->kind->value,
            'last_failure_detail' => $outcome->detail,
            'consecutive_failures' => DB::raw('consecutive_failures + 1'),
            'updated_at' => $now,
        ]);
    }

    private function failureDetail(UpstreamResponse $response): string
    {
        if ($response->status === 0) {
            return 'transport error: '.($response->transportError ?? 'unknown');
        }

        $body = trim($response->body) === '' ? 'empty body' : 'body '.strlen($response->body).' bytes';

        return "HTTP {$response->status}, {$body}".($response->retryAfter ? ", Retry-After {$response->retryAfter}" : ', no Retry-After');
    }
}
