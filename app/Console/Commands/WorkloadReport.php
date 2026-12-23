<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Upstream\FakeUpstreamClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Before/after numbers for the same workload. "Successful" here means the
 * stored data was verified against what the fake upstream served, not that
 * the queue job completed.
 */
class WorkloadReport extends Command
{
    protected $signature = 'workload:report';

    protected $description = 'Show refreshes, attempts per success, oldest wait and stored-data checks';

    public function handle(): int
    {
        $label = Cache::get('workload:label', '?');
        $this->info("Workload: {$label}   handler=".config('fansapi.handler'));

        $rows = [];
        foreach (Account::orderBy('slug')->get() as $account) {
            $attempts = RefreshAttempt::where('account_id', $account->id);
            $profiles = Profile::where('account_id', $account->id)->get();

            $claimed = (clone $attempts)->where('outcome', 'applied')->count();
            $verified = $profiles->filter(fn (Profile $p) => $this->isVerified($p))->count();
            $corrupted = $profiles->filter(fn (Profile $p) => $p->likes === 0 || $p->likes === null)->count();
            $totalAttempts = (clone $attempts)->count();
            $maxWait = (int) (clone $attempts)->max('queue_wait_ms');
            $pending = $profiles->whereNotNull('refresh_pending_since');
            $oldestPending = $pending->isEmpty() ? 0 : now()->diffInSeconds($pending->min('refresh_pending_since'), true);

            $rows[] = [
                $account->slug,
                $profiles->count(),
                $claimed,
                $verified,
                $corrupted,
                $totalAttempts,
                $verified ? round($totalAttempts / $verified, 2) : '-',
                round($maxWait / 1000, 1),
                $pending->count(),
                round($oldestPending, 1),
            ];
        }

        $this->table([
            'account', 'profiles', 'claimed ok', 'verified ok', 'likes 0/null',
            'attempts', 'attempts/verified', 'max wait (s)', 'still pending', 'oldest pending (s)',
        ], $rows);

        $demo = Profile::where('username', 'demo_creator')->first();
        if ($demo) {
            $this->line(sprintf(
                'demo_creator: likes=%s revision=%s format=%s last_success=%s last_failure=%s (%s)',
                $demo->likes ?? 'null', $demo->revision ?? 'null', $demo->payload_format ?? '-',
                $demo->last_success_at?->toTimeString() ?? '-', $demo->last_failure_at?->toTimeString() ?? '-',
                $demo->last_failure_kind ?? '-',
            ));
        }

        $this->line('Outcomes: '.RefreshAttempt::selectRaw('outcome, count(*) c')->groupBy('outcome')
            ->pluck('c', 'outcome')->map(fn ($c, $o) => "{$o}={$c}")->implode(', '));

        return self::SUCCESS;
    }

    /** Stored likes match what the upstream really served for the stored revision. */
    private function isVerified(Profile $p): bool
    {
        if ($p->revision === null || $p->likes === null || $p->last_success_at === null) {
            return false;
        }

        $served = (int) Cache::get("fake:rev:{$p->username}", 0);

        return $p->revision === $served && $p->likes === FakeUpstreamClient::likesFor($p->username, $p->revision);
    }
}
