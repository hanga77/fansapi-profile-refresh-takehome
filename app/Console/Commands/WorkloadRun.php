<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Services\RefreshDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Repeatable local workload with two accounts:
 *   - "noisy":   many profiles, the fake upstream returns a burst of 429s (no Retry-After)
 *   - "healthy": a few profiles incl. demo_creator (likes 120,000 at revision 10),
 *                a couple of empty-body 500s, otherwise valid NEW-format responses.
 *
 * Run it, then start workers (horizon or queue:work), then workload:report.
 */
class WorkloadRun extends Command
{
    protected $signature = 'workload:run
        {label : Name for this run, e.g. before or after}
        {--noisy=12 : Profiles on the noisy account}
        {--healthy=6 : Profiles on the healthy account}
        {--burst=30 : Number of 429 responses the noisy account will get}
        {--errors=2 : Number of empty 500 responses on the healthy account}
        {--format=new : Upstream format during the run: new or old}';

    protected $description = 'Reset demo data and queue a repeatable refresh workload';

    public function handle(RefreshDispatcher $dispatcher): int
    {
        $label = $this->argument('label');

        DB::transaction(function () {
            RefreshAttempt::query()->delete();
            Profile::query()->delete();
            Account::query()->delete();
        });

        $noisy = Account::create(['slug' => 'noisy', 'name' => 'Noisy agency']);
        $healthy = Account::create(['slug' => 'healthy', 'name' => 'Healthy agency']);

        // Last valid state before the upstream changed format.
        $profiles = [Profile::create([
            'account_id' => $healthy->id, 'username' => 'demo_creator', 'display_name' => 'Demo Creator',
            'likes' => 120_000, 'revision' => 10, 'payload_format' => 'top_level',
        ])];
        Cache::forever('fake:rev:demo_creator', 10);

        foreach (range(1, (int) $this->option('healthy') - 1) as $i) {
            $profiles[] = $this->seedProfile($healthy, "healthy_{$i}");
        }
        foreach (range(1, (int) $this->option('noisy')) as $i) {
            $profiles[] = $this->seedProfile($noisy, "noisy_{$i}");
        }

        Cache::forever('fake:format', $this->option('format'));
        Cache::forever('fake:429:noisy', (int) $this->option('burst'));
        Cache::forget('fake:429:healthy');
        Cache::forever('fake:500:healthy', (int) $this->option('errors'));
        Cache::forget('fake:500:noisy');
        Cache::forget("account-cooldown:{$noisy->id}");
        Cache::forget("account-cooldown:{$healthy->id}");
        Cache::forever('workload:label', $label);
        Cache::forever('workload:started_at', now()->toIso8601String());

        // Dispatch noisy first so it is ahead in the queue, which is the worst case.
        usort($profiles, fn ($a, $b) => ($b->account_id === $noisy->id) <=> ($a->account_id === $noisy->id));
        $queued = 0;
        foreach ($profiles as $profile) {
            $queued += $dispatcher->dispatch($profile) ? 1 : 0;
        }

        $this->info(sprintf(
            'Workload "%s" (handler=%s): %d jobs queued. noisy=%d profiles, burst=%d x 429; healthy=%d profiles, %d x empty 500; format=%s.',
            $label, config('fansapi.handler'), $queued, (int) $this->option('noisy'), (int) $this->option('burst'),
            (int) $this->option('healthy'), (int) $this->option('errors'), $this->option('format'),
        ));
        $this->line('Now start workers, then run: php artisan workload:report');

        return self::SUCCESS;
    }

    private function seedProfile(Account $account, string $username): Profile
    {
        $revision = 5;
        Cache::forever("fake:rev:{$username}", $revision);

        return Profile::create([
            'account_id' => $account->id,
            'username' => $username,
            'display_name' => ucfirst(str_replace('_', ' ', $username)),
            'likes' => \App\Upstream\FakeUpstreamClient::likesFor($username, $revision),
            'revision' => $revision,
            'payload_format' => 'top_level',
        ]);
    }
}
