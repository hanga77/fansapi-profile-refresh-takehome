<?php

namespace App\Upstream;

/**
 * Transport-level result of one upstream call. status 0 means the request
 * never got an HTTP answer (connect or read timeout).
 */
final class UpstreamResponse
{
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public readonly ?string $retryAfter = null,
        public readonly ?string $transportError = null,
        public readonly int $durationMs = 0,
    ) {
    }

    public static function timeout(string $error, int $durationMs = 0): self
    {
        return new self(status: 0, transportError: $error, durationMs: $durationMs);
    }
}
