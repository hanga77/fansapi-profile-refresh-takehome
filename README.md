# Profile refresh service (Laravel, Redis, Horizon)

*Originally built as a take-home technical test for a backend role at FansAPI, within a 6–7h time budget. Published here as-is, including the evidence of a real local run, as a sample of how I approach an incident: reproduce it, protect the data, fix it, and prove it under load.*

Small Laravel 13 service that refreshes creator profiles from an upstream API with Redis queues and Horizon, and the fix for the "stale or empty profiles, ever-older queue" incident.

## Setup

Requirements: PHP 8.3+ with `pcntl` (Linux, macOS or WSL), Composer, Redis on `127.0.0.1:6379` (`docker compose up -d` starts one).

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan test               # 40 passing
php artisan horizon             # workers (or: php artisan queue:work redis --queue=refresh --timeout=60)
```

No real upstream is called. `FANSAPI_UPSTREAM_DRIVER=fake` uses a scripted upstream (`app/Upstream/FakeUpstreamClient.php`) whose state lives in Redis, so all workers share it. The tests use `Http::fake()` with the fixtures in `tests/Fixtures/upstream`. The demo profile is a made-up `demo_creator`, not a real person.

## The failure

Symptoms: the oldest waiting job keeps getting older, workers report completed jobs, some profiles show stale or empty data, one busy account delays the others. No deploy since it started, so the cause is upstream behaviour meeting assumptions in our handler.

The original handler (`app/Jobs/LegacyRefreshProfile.php`, kept for reproduction) did four things wrong:

1. It read `likes` from the top level and defaulted a missing value to `0`. When the upstream moved likes into `profile: { likes }`, every refresh wrote `0`.
2. It marked every response as a successful refresh, including 429 and empty 500 responses. "Completed job" never meant "fresh data".
3. It waited for rate limits by `sleep()` inside the worker. A burst of 429s on one account held the workers, so other accounts queued behind it.
4. It ignored `revision`, so a late, older response could overwrite newer data.

## Evidence

Reproduction with the same tests run against both handlers:

```bash
FANSAPI_TEST_HANDLER=legacy php artisan test --filter=RefreshRegressionTest   # red: the incident
php artisan test                                                               # green: the fix
```

Real run (`FANSAPI_TEST_HANDLER=legacy`, PHP 8.3, full output in `evidence/legacy-tests.txt`): **9 failed, 2 passed (14 assertions)**.

```
FAILED  Tests\Feature\RefreshRegressionTest > new nested format is stored
  likes inside profile{} must be read
  Failed asserting that 0 is identical to 121000.

FAILED  Tests\Feature\RefreshRegressionTest > invalid body keeps last valid data and is not a success (×4: missing, negative, string, truncated)
  last valid likes must survive
  Failed asserting that 0 is identical to 120000.

FAILED  Tests\Feature\RefreshRegressionTest > 429 without retry after keeps data
  last valid likes must survive
  Failed asserting that 0 is identical to 120000.

FAILED  Tests\Feature\RefreshRegressionTest > empty 500 keeps data
  last valid likes must survive
  Failed asserting that 0 is identical to 120000.

FAILED  Tests\Feature\RefreshRegressionTest > older revision arriving last does not overwrite
  Failed asserting that 11 is identical to 12.

FAILED  Tests\Feature\RefreshRegressionTest > replaying the same response is a no op
  Failed asserting that 0 is identical to 121000.
```

What the broken handler records, per case (from the legacy run):

| Case | Stored likes | Counted as success? |
|---|---|---|
| New format `profile.likes = 121000`, revision 11 | 0 | yes |
| 429 without Retry-After (3 times) | 0 | yes |
| Empty-body 500 | 0 | yes |
| Revision 12 then late revision 11 | 121000 (older wins) | yes |

Confirmed against the real legacy run above: every case stores `likes=0` and is still counted as a successful refresh (`last_success_at` would be set, or the response is simply accepted) — exactly this table, line for line.

## The fix

**Protect the data** (`app/Upstream/ProfilePayloadParser.php`, `app/Services/ProfileRefresher.php`)
- Both formats are accepted. Likes must be a JSON integer ≥ 0. A missing value is invalid, an explicit `0` is valid, and negative, string, float and null values are rejected. `revision` is required.
- Validation happens before any write. A failed request or an invalid body only updates `last_attempt_*` and `last_failure_*`. `likes`, `revision` and `last_success_at` stay as they were.
- The write is a compare-and-set: `UPDATE ... WHERE revision IS NULL OR revision < :new`. A late older response becomes `stale_ignored`, and a replay of the same revision becomes `already_applied`. Neither changes the data. This holds across workers because the database decides, not the timing.
- `username` is unique. Creation uses `createOrFirst`, so concurrent jobs cannot create duplicate profiles.
- Refresh interval: more than 100,000 likes means every 24 h, exactly 100,000 or fewer means every 72 h (`RefreshSchedule`).
- `RefreshDispatcher` claims `refresh_pending_since` with a conditional UPDATE before dispatching, and the job is `ShouldBeUnique` per profile. Work that is already pending is not queued again.

**Keep the queue moving** (`app/Jobs/RefreshProfile.php`, `app/Upstream/RetryPolicy.php`, `app/Jobs/Middleware`)

| Kind | Examples | Behaviour | Max attempts |
|---|---|---|---|
| rate_limited | 429 | Release with Retry-After if present, else exponential backoff with full jitter (5 s doubling, cap 300 s). Also starts an account cooldown. | 8 |
| timeout | connect/read timeout | Release, backoff with jitter (2 s doubling, cap 60 s) | 4 |
| transient | 5xx, 408, empty 500 | Same as timeout | 5 |
| invalid_payload | 200 with unusable body | Fail this run, keep data, retry in 60 min | 1 |
| permanent | 401, 403, 404 | Fail this run, keep data, retry in 60 min | 1 |

The run also ends after 6 h (`retryUntil`), and after 3 unexpected exceptions (`maxExceptions`).

Account isolation:
- `AccountCooldown`: after a 429, jobs of that account are released straight back for the cooldown period without calling the upstream. The worker is free in milliseconds instead of sleeping.
- `AccountConcurrencyLimit`: at most 2 jobs per account call the upstream at once (Redis lock slots, the TTL is longer than the job timeout so a crashed worker's slot frees itself).
- `WithoutOverlapping("profile:{id}")`: two workers never process the same profile at the same time, even if a job is duplicated.

**Timeouts.** They must be strictly ordered:

```
HTTP timeout (10 s, connect 3 s) < job $timeout (30 s) < Horizon supervisor timeout (60 s) < REDIS_QUEUE_RETRY_AFTER (90 s)
```

- The HTTP call gives up before the job is killed, so we record a `timeout` outcome rather than a dead process.
- The supervisor timeout kills a stuck worker.
- `retry_after` is how long Redis waits before it hands a reserved job to another worker. If it were shorter than the time a job can legitimately run, a second worker would pick up an attempt that is still in progress. That is the "two workers on the same long-running attempt" problem. `WithoutOverlapping` and the revision compare-and-set make it harmless even if it happens.

**Observability.**
- Every upstream call writes one `refresh_attempts` row (account, profile, run_id, attempt, outcome, HTTP status, revision, duration, queue wait) and a log line `profile.refresh.<event>` with the same ids.
- Every one of those log lines also carries `memory_peak_mb`: `memory_get_peak_usage(true)` for the worker process, in MB. Horizon recycles a worker after `maxJobs`/`maxTime`, so the last value logged before a worker exits is that worker's peak for the run.
- The upstream token is only sent as a header and never logged.
- Profiles keep `last_attempt_*`, `last_success_at` and `last_failure_*` separate.
- Horizon alerts when the `refresh` queue waits more than 60 s.
- Scout (database driver) backs `php artisan profiles:search demo`.

**Memory.** Kept bounded on purpose, since one worker can process many jobs in a row:
- `RefreshDispatcher::dispatchDue()` pages through due profiles with `limit()`, never the whole table.
- A queued job (`RefreshProfile`, `LegacyRefreshProfile`) carries only `profileId` and `accountId`, not a model or the payload.
- Horizon's `refresh-supervisor` caps `memory` (128 MB) and recycles a worker after `maxJobs` (1000) or `maxTime` (3600 s), so a slow leak cannot grow unbounded.
- The workload below is deliberately small (12 + 6 profiles, 50 ms fake latency) so a full before/after run finishes in well under a minute and stays cheap to repeat.

## Workload: before and after

Two accounts:
- **noisy**: 12 profiles, the upstream returns 30 × 429 with no Retry-After.
- **healthy**: 6 profiles including `demo_creator` (120,000 likes at revision 10), with 2 × empty 500.

The upstream uses the new format throughout. Latency is 50 ms per call, with 4 Horizon processes.

```bash
# before
FANSAPI_HANDLER=legacy php artisan workload:run before
FANSAPI_HANDLER=legacy php artisan horizon        # stop with Ctrl+C when the queue is empty
php artisan workload:report

# after
php artisan workload:run after
php artisan horizon
php artisan workload:report
```

`workload:report` counts a refresh as successful only when the stored likes and revision match what the upstream really served ("verified ok"). It does not trust job completion.

Real runs, full output in `evidence/workload-before.txt` and `evidence/workload-after.txt`:

**Before** (`FANSAPI_HANDLER=legacy`):

| account | profiles | claimed ok | verified ok | likes 0/null | attempts | attempts/verified | max wait (s) | still pending |
|---|---|---|---|---|---|---|---|---|
| healthy | 6 | 6 | **0** | 6 | 6 | - | 46.6 | 0 |
| noisy | 12 | 12 | **0** | 12 | 34 | - | 46.9 | 0 |

`demo_creator`: `likes=0 revision=10` — every profile corrupted, every one counted as a success.

**After** (fixed handler):

| account | profiles | claimed ok | verified ok | likes 0/null | attempts | attempts/verified | max wait (s) | still pending |
|---|---|---|---|---|---|---|---|---|
| healthy | 6 | 6 | **6** | 0 | 8 | 1.33 | 35.8 | 0 |
| noisy | 12 | 9 | **9** | 0 | 39 | 4.33 | 2197.4 | 0 |

`demo_creator`: `likes=121000 revision=11`, `last_success_at=23:21:36`, `last_failure_at=23:21:34 (transient)` — correct, and the two timestamps stay distinguishable. 3 of the 12 noisy profiles exhausted their retries and gave up (`likes 0/null=0`: their old data was kept, not zeroed).

**[FILL, peak memory]** Peak worker memory for the "after" run (`grep -o '"memory_peak_mb":[0-9.]*' storage/logs/laravel.log | cut -d: -f2 | sort -n | tail -1`): **32.0 MB**.

**Observed:** healthy refreshed fully within seconds while noisy was still absorbing its 30×429 burst — one account's throttling never delayed the other (see `evidence/log-trace.txt`). Noisy's 429 budget (30) was shared across its 12 profiles; once it reached 0, every remaining profile's next attempt succeeded. The exponential backoff (capped at 300s) meant the noisy account took about 36 minutes wall-clock to fully settle — slow, but each job released the worker immediately (`deferred_cooldown`, no upstream call) instead of blocking it, so this never stole capacity from the healthy account.

**Worker crash replay.** `test_replay_after_database_write_does_not_change_data` runs the same job twice after the first one wrote to the database, which is what Redis does when a worker dies before acknowledging. The second run is `already_applied` and nothing changes.

**Real `kill -9` during the workload.** Done: with a small workload (30 jobs, artificially inflated fake latency so the window was wide enough to hit), a Horizon worker process was killed with `kill -9` while it was mid-upstream-call for `profile_id=83`. The job then went silent (no `retry`/`applied`/`failed` line) until the queue's reserved-job timeout elapsed, then came back, retried, and applied successfully with no data loss (`evidence/worker-kill-replay.txt`):

```
[00:09:32] profile.refresh.attempt    profile_id=83 attempt=1 queue_wait_ms=45879   <- worker killed right after this
  (silence — the reserved job is invisible to the queue until its timeout)
[00:11:35] profile.refresh.attempt    profile_id=83 attempt=1 queue_wait_ms=169392  <- same job_id, replayed
[00:11:51] profile.refresh.applied    profile_id=83 revision=6
```

Final `workload:report` for that run: 30/30 claimed and verified, 0 corrupted. This is the scenario `test_replay_after_database_write_does_not_change_data` simulates in the test suite; this is the same thing with a real killed process instead of a simulated redelivery.

What it does not prove: a crash mid-database-write (the compare-and-set UPDATE is a single statement, so this would need killing the MySQL/SQLite process itself, not the worker), a lock that outlives its TTL, or Redis failing over.

## Remaining limits

- The fake upstream is the only one exercised end to end. The HTTP client is covered by `Http::fake`.
- Cooldowns and slots are per account. A global upstream limit shared by all accounts would need a global token bucket.
- `invalid_payload` and `permanent` failures only retry an hour later. A format change upstream would leave data stale, not corrupted, until fixed. That is the trade-off I chose.
- Attempt counting uses the `refresh_attempts` table, so the database is on the hot path.

Nothing from the brief's checklist was skipped. Two things worth flagging:
- `WorkloadRun`/`WorkloadReport` have no automated test coverage of their own (they are exercised manually for the evidence in this README, not under `php artisan test`). Low risk since they only orchestrate code that is otherwise tested, but it means a change to them would not be caught by the test suite.
- `AccountCooldown::start()`'s read-then-write (`Cache::get` then `Cache::put`) is not atomic. Under true concurrent writers it could in theory let a shorter cooldown win a race and slightly shorten the cooldown. Not observed in this workload (a single worker calls `start()` at a time per account in practice, since it is only called from inside the job that just got rate-limited), but a `Cache::lock()` around it would close the gap.

## Next scaling limit (50 M jobs/day, about 579/s on average)

What I would measure first:
- the peak arrival rate per minute, not the daily average;
- p50 and p99 job duration, split into upstream time and database time;
- concurrent jobs per account and for the largest accounts;
- retry amplification (attempts per verified success, per failure kind);
- Redis memory and ops/s for the queues, delayed set and locks;
- database writes per second and lock waits;
- the upstream rate limits per account and overall.

Likely first bottleneck in this design: the database. Each attempt does a few small writes (profile update, attempt row, the count for the attempt limit). At several hundred jobs per second plus retries, that is thousands of writes per second.

First change: move the attempt count into the job payload or Redis, batch or sample the `refresh_attempts` rows (or send them to a metrics pipeline), and keep the single compare-and-set UPDATE on the profile as the only synchronous write.

Next after that:
- shard queues by account size, so the largest accounts get their own supervisors;
- replace polling `next_refresh_at` with a time-bucketed schedule.

A local run of a few dozen jobs proves none of this. It only shows the behaviour.

## Production plan

**First 15 minutes**
1. Check Horizon wait time and failed jobs per account, upstream 429/5xx rates, and the share of `likes = 0` among profiles updated since the incident started.
2. Mitigate before fixing. Pause the scheduler (`profiles:schedule-due`) so the backlog stops growing, and lower Horizon `maxProcesses` for the refresh queue if the upstream is throttling everyone.
3. Snapshot the profiles that changed since the incident started, so they can be restored from the last good revision.

**Rollout**
1. Deploy behind `FANSAPI_HANDLER`. Run the migration, which only adds columns.
2. Switch on for one account, then 10 %, then all.
3. Restore profiles that were zeroed. After the fix, they come back on their next refresh because their revision is still old.

**Roll back** if the verified success rate drops, attempts per success rise above roughly 2, or the queue wait grows after the switch. The flag returns to the old handler without a deploy, but the old handler corrupts data, so rolling back should be a last resort. Pausing refreshes is safer.

**Verify recovery**
- Oldest waiting job age is back under the alert threshold.
- `likes = 0` with `payload_format = top_level` stops appearing.
- Verified refreshes per hour match the schedule.
- The noisy account shows cooldowns but the other accounts keep their throughput.

## Time spent

Started around 17:00. About 8 hours total so far (setup included). This is above the brief's suggested 6–7h budget; most of the extra time went into getting a working PHP 8.3 + Composer environment running locally (native PHP install problems, then a Docker-based setup), not into the application code itself. No fine-grained per-step timing was kept.
