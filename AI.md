# AI use

## Tools

- Claude (Anthropic), in a chat session. It drafted the project structure, the code, the tests and a first version of the README.
- No other AI tool was used.

## What I checked myself

- I ran `php artisan test` with both handlers myself and read the failures (saved in `evidence/legacy-tests.txt` and `evidence/fixed-tests.txt`).
- I ran the workload before and after under real Horizon workers and compared the stored data in `workload:report`, not only job counts (`evidence/workload-before.txt`, `evidence/workload-after.txt`).
- I read `app/Upstream`, `app/Services` and `app/Jobs` in detail, in particular the compare-and-set in `ProfileRefresher::evaluate()` and the retry/cooldown middleware (`AccountCooldown`, `AccountConcurrencyLimit`), to be able to explain every line, as the brief requires.

## Incorrect or risky suggestions caught

- **During drafting.** A `usort` comparator was written as `a === x <=> b === y` without parentheses. That does not parse in PHP. It was caught by `php -l` and fixed.
- **Treating a completed job as success.** The first idea was to count "refresh succeeded" from job completion. That is exactly the bug in the brief. The report now verifies stored likes and revision against what the upstream served.
- **Defaulting likes to 0.** Rejected. A missing likes value is invalid, and only an explicit 0 is stored.
- **A big-integer edge case.** A later review (a QA pass) found that `ProfilePayloadParser::validLikes()` rejected a `likes` value too large for PHP's native int (`json_decode`'s `JSON_BIGINT_AS_STRING` turns it into a digit string). The first fix for this was too permissive and wrongly accepted a genuine JSON string like `"120000"` as valid, which broke the existing rejection tests. Caught by rerunning the full suite after the fix, not by reasoning about it in advance — fixed by only treating a digit string as a big integer when its value actually exceeds `PHP_INT_MAX`.

## Not verified

- The AI could not run Laravel in its own environment because Composer packages could not be downloaded there. Every Laravel-specific behaviour was only checked when I ran it locally: `withFakeQueueInteractions`, `Http::failedConnection`, `createOrFirst` on SQLite, `ShouldBeUnique` together with `WithoutOverlapping`, Horizon config keys. Confirmed on PHP 8.3 with real Redis and Horizon (not sqlite-in-memory, not mocked): `php artisan test` is 40/40 green, the legacy handler reproduces the incident (`evidence/legacy-tests.txt`, 9/11 failing), and both workload runs under real Horizon workers match the stored-data checks in `workload:report` (`evidence/workload-before.txt`, `evidence/workload-after.txt`).
- A real worker crash was tested: a Horizon worker process was killed with `kill -9` while mid-upstream-call for a real job, under a real Horizon supervisor. The job went silent until the queue's reserved-job timeout, then replayed and applied correctly with no data loss (`evidence/worker-kill-replay.txt`). Not tested: a crash during the database write itself, or a Redis failover.
- No test against a real upstream. All upstream behaviour is simulated.
