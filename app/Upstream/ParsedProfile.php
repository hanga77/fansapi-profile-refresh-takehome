<?php

namespace App\Upstream;

final class ParsedProfile
{
    public function __construct(
        public readonly int $likes,
        public readonly int $revision,
        public readonly string $format,
    ) {
    }
}
