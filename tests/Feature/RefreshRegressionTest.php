<?php

namespace Tests\Feature;

use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshesProfiles;
use Tests\TestCase;

/**
 * The incident, as tests. Green with the fixed handler.
 * Red with FANSAPI_TEST_HANDLER=legacy (the reproduction).
 */
class RefreshRegressionTest extends TestCase
{
    use RefreshDatabase, RefreshesProfiles;

    public function test_new_nested_format_is_stored(): void
    {
        $profile = $this->demoProfile();
        $this->upstreamReturns([200, $this->fixture('new_format_rev11.json'), []]);

        $this->refreshOnce($profile);

        $profile->refresh();
        $this->assertSame(121_000, $profile->likes, 'likes inside profile{} must be read');
        $this->assertSame(11, $profile->revision);
        $this->assertNotNull($profile->last_success_at);
    }

    public function test_old_top_level_format_is_still_accepted(): void
    {
        $profile = $this->demoProfile(['likes' => 1, 'revision' => 9]);
        $this->upstreamReturns([200, $this->fixture('old_format_rev10.json'), []]);

        $this->refreshOnce($profile);

        $profile->refresh();
        $this->assertSame(120_000, $profile->likes);
        $this->assertSame(10, $profile->revision);
    }

    public function test_explicit_zero_likes_is_valid(): void
    {
        $profile = $this->demoProfile();
        $this->upstreamReturns([200, $this->fixture('new_format_zero_likes.json'), []]);

        $this->refreshOnce($profile);

        $profile->refresh();
        $this->assertSame(0, $profile->likes);
        $this->assertSame(11, $profile->revision);
        $this->assertNotNull($profile->last_success_at);
    }

    public static function invalidBodies(): array
    {
        return [
            'missing likes' => ['missing_likes.json'],
            'negative likes' => ['negative_likes.json'],
            'string likes' => ['string_likes.json'],
            'truncated json' => ['truncated.json'],
        ];
    }

    #[DataProvider('invalidBodies')]
    public function test_invalid_body_keeps_last_valid_data_and_is_not_a_success(string $fixture): void
    {
        $profile = $this->demoProfile();
        $this->upstreamReturns([200, $this->fixture($fixture), []]);

        $this->refreshOnce($profile);

        $this->assertKeptLastValidData($profile->refresh(), 'invalid_payload');
    }

    public function test_429_without_retry_after_keeps_data(): void
    {
        $profile = $this->demoProfile();
        $body = $this->fixture('rate_limited_429.json');
        // Legacy retries 3 times inline, so give it three 429s.
        $this->upstreamReturns([429, $body, []], [429, $body, []], [429, $body, []]);

        $this->refreshOnce($profile);

        $this->assertKeptLastValidData($profile->refresh(), 'rate_limited');
    }

    public function test_empty_500_keeps_data(): void
    {
        $profile = $this->demoProfile();
        $this->upstreamReturns([500, '', []]);

        $this->refreshOnce($profile);

        $this->assertKeptLastValidData($profile->refresh(), 'transient');
    }

    public function test_older_revision_arriving_last_does_not_overwrite(): void
    {
        $profile = $this->demoProfile();
        $this->upstreamReturns(
            [200, $this->fixture('new_format_rev12.json'), []],
            [200, $this->fixture('new_format_rev11.json'), []], // late, older
        );

        $this->refreshOnce($profile);
        $this->refreshOnce($profile);

        $profile->refresh();
        $this->assertSame(12, $profile->revision);
        $this->assertSame(122_000, $profile->likes);
    }

    public function test_replaying_the_same_response_is_a_no_op(): void
    {
        $profile = $this->demoProfile();
        $body = $this->fixture('new_format_rev11.json');
        $this->upstreamReturns([200, $body, []], [200, $body, []]);

        $first = $this->refreshOnce($profile);
        $successAt = $profile->refresh()->last_success_at;
        $second = $this->refreshOnce($profile);

        $profile->refresh();
        $this->assertSame(121_000, $profile->likes);
        $this->assertSame(11, $profile->revision);
        $this->assertSame(1, Profile::where('username', 'demo_creator')->count());
        if (! $this->usingLegacy()) {
            $this->assertSame('applied', $first->status);
            $this->assertSame('already_applied', $second->status);
            $this->assertEquals($successAt, $profile->last_success_at, 'a replay is not a new success');
        }
    }

    private function assertKeptLastValidData(Profile $profile, string $kind): void
    {
        $this->assertSame(120_000, $profile->likes, 'last valid likes must survive');
        $this->assertSame(10, $profile->revision);
        $this->assertNull($profile->last_success_at, 'a failed or invalid response is not a successful refresh');
        $this->assertNotNull($profile->last_attempt_at);
        $this->assertNotNull($profile->last_failure_at);
        $this->assertSame($kind, $profile->last_failure_kind);
    }
}
