<?php

namespace App\Upstream;

enum FailureKind: string
{
    case RateLimited = 'rate_limited';   // 429: back off, cool the whole account down
    case Timeout = 'timeout';            // connect/read timeout: retry with backoff
    case Transient = 'transient';        // 5xx, 408, empty 500: retry with backoff
    case Invalid = 'invalid_payload';    // 200 but unusable body: keep old data, no fast retry
    case Permanent = 'permanent';        // 401/403/404/other 4xx: do not retry this run

    public function isRetryable(): bool
    {
        return match ($this) {
            self::RateLimited, self::Timeout, self::Transient => true,
            self::Invalid, self::Permanent => false,
        };
    }
}
