<?php

namespace App\Services;

use App\Upstream\FailureKind;

/** Result of one refresh attempt, as decided by ProfileRefresher. */
final class RefreshOutcome
{
    public const APPLIED = 'applied';            // new revision stored
    public const ALREADY_APPLIED = 'already_applied'; // same revision seen again (replay / duplicate job)
    public const STALE_IGNORED = 'stale_ignored';    // older revision arrived late, newer data kept
    public const FAILED = 'failed';              // see $kind

    private function __construct(
        public readonly string $status,
        public readonly ?FailureKind $kind = null,
        public readonly ?int $httpStatus = null,
        public readonly ?int $revision = null,
        public readonly ?string $detail = null,
        public readonly ?int $retryAfter = null,
    ) {
    }

    public static function applied(int $revision, int $httpStatus = 200): self
    {
        return new self(self::APPLIED, httpStatus: $httpStatus, revision: $revision);
    }

    public static function alreadyApplied(int $revision): self
    {
        return new self(self::ALREADY_APPLIED, httpStatus: 200, revision: $revision);
    }

    public static function staleIgnored(int $revision, int $stored): self
    {
        return new self(self::STALE_IGNORED, httpStatus: 200, revision: $revision,
            detail: "response revision {$revision} <= stored revision {$stored}");
    }

    public static function failed(FailureKind $kind, ?int $httpStatus, string $detail, ?int $retryAfter = null): self
    {
        return new self(self::FAILED, $kind, $httpStatus, detail: mb_substr($detail, 0, 500), retryAfter: $retryAfter);
    }

    /** True when the profile now holds data at least as new as this response. */
    public function isSuccess(): bool
    {
        return in_array($this->status, [self::APPLIED, self::ALREADY_APPLIED, self::STALE_IGNORED], true);
    }

    public function label(): string
    {
        return $this->status === self::FAILED ? $this->kind->value : $this->status;
    }
}
