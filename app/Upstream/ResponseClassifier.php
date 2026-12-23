<?php

namespace App\Upstream;

/**
 * Decides what kind of failure (if any) an upstream response is.
 * Returns null for a 2xx answer, which still has to pass the parser.
 */
final class ResponseClassifier
{
    public function classify(UpstreamResponse $response): ?FailureKind
    {
        $status = $response->status;

        return match (true) {
            $status === 0 => FailureKind::Timeout,
            $status === 429 => FailureKind::RateLimited,
            $status === 408, $status >= 500 => FailureKind::Transient,
            $status >= 200 && $status < 300 => null,
            default => FailureKind::Permanent, // 401, 403, 404, other 4xx, 3xx
        };
    }

    /**
     * Retry-After as seconds, or null when absent or unusable.
     * Supports both delta-seconds and an HTTP date.
     */
    public function retryAfterSeconds(UpstreamResponse $response, ?int $now = null): ?int
    {
        $value = $response->retryAfter;
        if ($value === null || trim($value) === '') {
            return null;
        }

        $value = trim($value);
        if (ctype_digit($value)) {
            return (int) $value;
        }

        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return null;
        }

        return max(0, $timestamp - ($now ?? time()));
    }
}
