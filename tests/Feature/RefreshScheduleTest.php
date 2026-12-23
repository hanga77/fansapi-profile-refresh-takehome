<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshesProfiles;
use Tests\TestCase;

class RefreshScheduleTest extends TestCase
{
    use RefreshDatabase, RefreshesProfiles;

    public static function thresholds(): array
    {
        return [
            'above 100k => 24h' => [100_001, 24],
            'exactly 100k => 72h' => [100_000, 72],
            'below 100k => 72h' => [99_999, 72],
            'zero => 72h' => [0, 72],
        ];
    }

    #[DataProvider('thresholds')]
    public function test_next_refresh_depends_on_likes(int $likes, int $hours): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-22 12:00:00'));
        $profile = $this->demoProfile();
        $body = json_encode(['revision' => 11, 'profile' => ['likes' => $likes]]);
        $this->upstreamReturns([200, $body, []]);

        $this->refreshOnce($profile);

        $this->assertEquals(
            CarbonImmutable::parse('2026-12-22 12:00:00')->addHours($hours),
            $profile->refresh()->next_refresh_at,
        );
    }
}
