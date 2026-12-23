<?php

namespace Tests\Feature;

use App\Jobs\Middleware\AccountConcurrencyLimit;
use App\Jobs\Middleware\AccountCooldown;
use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Services\RefreshDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesProfiles;
use Tests\TestCase;

/** Queue behaviour of the fixed job: retries, give-up, isolation, duplicates. */
class RefreshJobTest extends TestCase
{
    use RefreshDatabase, RefreshesProfiles;

    private function runJob(RefreshProfile $job): RefreshProfile
    {
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    }

    public function test_success_completes_and_clears_pending(): void
    {
        $profile = $this->demoProfile(['refresh_pending_since' => now()]);
        $this->upstreamReturns([200, $this->fixture('new_format_rev11.json'), []]);

        $job = $this->runJob(new RefreshProfile($profile->id, $profile->account_id));

        $job->assertNotFailed();
        $job->assertNotReleased();
        $this->assertNull($profile->refresh()->refresh_pending_since);
        $this->assertSame(1, RefreshAttempt::where('outcome', 'applied')->count());
    }

    public function test_429_releases_with_backoff_and_cools_the_account_down(): void
    {
        $profile = $this->demoProfile();
        $this->upstreamReturns([429, $this->fixture('rate_limited_429.json'), []]);

        $job = $this->runJob(new RefreshProfile($profile->id, $profile->account_id));

        $job->assertReleased();
        $job->assertNotFailed();
        $this->assertGreaterThan(time(), (int) Cache::get(AccountCooldown::key($profile->account_id)));
        $this->assertSame(120_000, $profile->refresh()->likes);
    }

    public function test_cooldown_defers_jobs_of_that_account_without_calling_upstream(): void
    {
        $profile = $this->demoProfile();
        AccountCooldown::start($profile->account_id, 30);
        Http::fake();

        $job = (new RefreshProfile($profile->id, $profile->account_id))->withFakeQueueInteractions();
        $called = false;
        (new AccountCooldown())->handle($job, function () use (&$called) { $called = true; });

        $this->assertFalse($called, 'the job must not run while its account is cooling down');
        $job->assertReleased();
        Http::assertNothingSent();
    }

    public function test_other_accounts_are_not_affected_by_a_cooldown(): void
    {
        $busy = $this->demoProfile();
        $other = Account::create(['slug' => 'other', 'name' => 'Other']);
        $otherProfile = Profile::create(['account_id' => $other->id, 'username' => 'other_1', 'likes' => 10, 'revision' => 1]);
        AccountCooldown::start($busy->account_id, 30);

        $job = (new RefreshProfile($otherProfile->id, $other->id))->withFakeQueueInteractions();
        $called = false;
        (new AccountCooldown())->handle($job, function () use (&$called) { $called = true; });

        $this->assertTrue($called);
        $job->assertNotReleased();
    }

    public function test_per_account_concurrency_limit_releases_when_slots_are_taken(): void
    {
        $profile = $this->demoProfile();
        $held = Cache::lock("account-slot:{$profile->account_id}:1", 60);
        $this->assertTrue($held->get());

        $job = (new RefreshProfile($profile->id, $profile->account_id))->withFakeQueueInteractions();
        $called = false;
        (new AccountConcurrencyLimit(1, 60))->handle($job, function () use (&$called) { $called = true; });

        $this->assertFalse($called);
        $job->assertReleased();
        $held->release();
    }

    public function test_permanent_error_fails_without_retry_and_keeps_data(): void
    {
        $profile = $this->demoProfile(['refresh_pending_since' => now()]);
        $this->upstreamReturns([404, '{"error":"not found"}', []]);

        $job = $this->runJob(new RefreshProfile($profile->id, $profile->account_id));
        $job->failed(null); // what the worker calls after fail()

        $job->assertFailed();
        $job->assertNotReleased();
        $profile->refresh();
        $this->assertSame(120_000, $profile->likes);
        $this->assertNull($profile->refresh_pending_since);
        $this->assertTrue($profile->next_refresh_at->isFuture(), 'retried later, not immediately');
    }

    public function test_timeouts_stop_after_the_retry_limit(): void
    {
        $profile = $this->demoProfile();
        Http::fake(['upstream.test/*' => Http::failedConnection()]);
        $job = new RefreshProfile($profile->id, $profile->account_id);

        // Three earlier timeouts in the same run: the 4th is the last allowed.
        foreach (range(1, 3) as $n) {
            RefreshAttempt::create([
                'profile_id' => $profile->id, 'account_id' => $profile->account_id, 'run_id' => $job->runId,
                'attempt' => $n, 'handler' => 'fixed', 'outcome' => 'timeout',
            ]);
        }

        $this->runJob($job)->assertFailed();
        $this->assertSame('timeout', $profile->refresh()->last_failure_kind);
    }

    public function test_dispatcher_does_not_queue_a_profile_that_is_already_pending(): void
    {
        Queue::fake();
        $profile = $this->demoProfile();
        $dispatcher = app(RefreshDispatcher::class);

        $this->assertTrue($dispatcher->dispatch($profile));
        $this->assertFalse($dispatcher->dispatch($profile->fresh()));

        Queue::assertPushed(RefreshProfile::class, 1);
    }

    public function test_concurrent_creation_does_not_duplicate_profiles(): void
    {
        $account = Account::create(['slug' => 'a', 'name' => 'A']);

        $first = Profile::createOrFirst(['username' => 'dup'], ['account_id' => $account->id]);
        $second = Profile::createOrFirst(['username' => 'dup'], ['account_id' => $account->id]);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Profile::where('username', 'dup')->count());
    }

    public function test_replay_after_database_write_does_not_change_data(): void
    {
        // Simulates a worker that wrote to the DB, then died before acking:
        // the queue delivers the same job again.
        $profile = $this->demoProfile();
        $body = $this->fixture('new_format_rev11.json');
        $this->upstreamReturns([200, $body, []], [200, $body, []]);
        $job = new RefreshProfile($profile->id, $profile->account_id);

        // Carbon instances with the same value are not the same object, so
        // compare by value instead of with assertSame on the raw attributes.
        $normalize = fn (array $attrs) => array_map(
            fn ($v) => $v instanceof \DateTimeInterface ? $v->format(DATE_ATOM) : $v,
            $attrs,
        );

        $this->runJob($job);
        $afterFirst = $normalize($profile->refresh()->only(['likes', 'revision', 'last_success_at']));
        $this->runJob(unserialize(serialize($job)));

        $this->assertSame($afterFirst, $normalize($profile->refresh()->only(['likes', 'revision', 'last_success_at'])));
        $this->assertSame(['applied', 'already_applied'], RefreshAttempt::orderBy('id')->pluck('outcome')->all());
    }
}
