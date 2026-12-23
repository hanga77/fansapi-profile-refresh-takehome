<?php

namespace App\Upstream;

use App\Models\Profile;
use Illuminate\Support\Facades\Cache;

/**
 * Scripted local upstream used by the workload. State lives in the cache
 * (Redis in the workload), so every Horizon worker sees the same script.
 *
 * Keys:
 *   fake:format                  "old" (likes at top level) or "new" (profile.likes)
 *   fake:429:{accountSlug}       number of 429s (no Retry-After) still to return for that account
 *   fake:500:{accountSlug}       number of empty-body 500s still to return
 *   fake:rev:{username}          last revision served for that username
 */
final class FakeUpstreamClient implements UpstreamClient
{
    public function __construct(private readonly int $latencyMs = 0)
    {
    }

    public function fetch(Profile $profile): UpstreamResponse
    {
        if ($this->latencyMs > 0) {
            usleep($this->latencyMs * 1000);
        }

        $account = $profile->account->slug;

        if ($this->consume("fake:429:{$account}")) {
            return new UpstreamResponse(status: 429, body: '{"error":"too many requests"}', durationMs: $this->latencyMs);
        }

        if ($this->consume("fake:500:{$account}")) {
            return new UpstreamResponse(status: 500, body: '', durationMs: $this->latencyMs);
        }

        $revision = (int) Cache::increment("fake:rev:{$profile->username}");
        $likes = self::likesFor($profile->username, $revision);

        $body = Cache::get('fake:format', 'new') === 'old'
            ? ['username' => $profile->username, 'likes' => $likes, 'revision' => $revision]
            : ['username' => $profile->username, 'revision' => $revision, 'profile' => ['likes' => $likes]];

        return new UpstreamResponse(status: 200, body: json_encode($body), durationMs: $this->latencyMs);
    }

    /** Deterministic likes: the demo profile grows 1,000 per revision from 120,000 at revision 10. */
    public static function likesFor(string $username, int $revision): int
    {
        if ($username === 'demo_creator') {
            return 120_000 + max(0, $revision - 10) * 1_000;
        }

        return (crc32($username) % 200_000) + $revision;
    }

    /** Atomically take one scripted failure. Works across workers with Redis. */
    private function consume(string $key): bool
    {
        if (! Cache::has($key)) {
            return false;
        }

        return Cache::decrement($key) >= 0;
    }
}
