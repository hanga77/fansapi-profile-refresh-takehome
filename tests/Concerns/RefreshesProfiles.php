<?php

namespace Tests\Concerns;

use App\Jobs\LegacyRefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Services\ProfileRefresher;
use App\Services\RefreshOutcome;
use Illuminate\Support\Facades\Http;

/**
 * Shared helpers. Set FANSAPI_TEST_HANDLER=legacy to run the regression
 * tests against the original broken handler: they are expected to FAIL.
 */
trait RefreshesProfiles
{
    protected function fixture(string $name): string
    {
        return file_get_contents(base_path("tests/Fixtures/upstream/{$name}"));
    }

    /** demo_creator with its last valid state: likes 120,000 at revision 10. */
    protected function demoProfile(array $overrides = []): Profile
    {
        $account = Account::firstOrCreate(['slug' => 'healthy'], ['name' => 'Healthy agency']);

        return Profile::create(array_merge([
            'account_id' => $account->id,
            'username' => 'demo_creator',
            'likes' => 120_000,
            'revision' => 10,
            'payload_format' => 'top_level',
        ], $overrides))->fresh();
    }

    /** Queue the given upstream responses in order: [status, body, headers]. */
    protected function upstreamReturns(array ...$responses): void
    {
        $sequence = Http::sequence();
        foreach ($responses as [$status, $body, $headers]) {
            $sequence->push($body, $status, $headers ?? []);
        }

        Http::fake(['upstream.test/*' => $sequence]);
    }

    protected function usingLegacy(): bool
    {
        return env('FANSAPI_TEST_HANDLER') === 'legacy';
    }

    /** One refresh with whichever handler is under test. */
    protected function refreshOnce(Profile $profile): ?RefreshOutcome
    {
        if ($this->usingLegacy()) {
            $job = new LegacyRefreshProfile($profile->id, $profile->account_id);
            app()->call([$job, 'handle']);

            return null;
        }

        [$outcome] = app(ProfileRefresher::class)->attempt($profile->fresh(['account']));

        return $outcome;
    }
}
