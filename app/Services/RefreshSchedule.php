<?php

namespace App\Services;

use Carbon\CarbonImmutable;

final class RefreshSchedule
{
    public function __construct(
        private readonly int $threshold = 100_000,
        private readonly int $popularHours = 24,
        private readonly int $defaultHours = 72,
    ) {
    }

    /** More than 100,000 likes => every 24h. Exactly 100,000 or less => every 72h. */
    public function intervalHours(?int $likes): int
    {
        return ($likes !== null && $likes > $this->threshold) ? $this->popularHours : $this->defaultHours;
    }

    public function nextRefreshAt(?int $likes, CarbonImmutable $from): CarbonImmutable
    {
        return $from->addHours($this->intervalHours($likes));
    }
}
