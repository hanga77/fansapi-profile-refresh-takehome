<?php

namespace Tests\Unit;

use App\Upstream\ProfilePayloadParser;
use PHPUnit\Framework\TestCase;

/**
 * QA gap (see QA_REPORT.md): the brief says "negative or non-numeric values
 * are rejected" for likes, implying every other non-negative numeric value
 * must be accepted. ProfilePayloadParser::parse() decodes the body with
 * JSON_BIGINT_AS_STRING, so a JSON integer literal beyond PHP_INT_MAX
 * arrives as a PHP *string*, not an int. validLikes() then rejects it with
 * reason "non_numeric_likes", even though the upstream sent a perfectly
 * well-formed, non-negative JSON integer -- it is simply too large for a
 * 64-bit PHP int.
 *
 * Effect in production: a creator whose like count (or whose upstream's
 * revision counter) ever exceeds 9,223,372,036,854,775,807 would have every
 * single refresh permanently rejected as "invalid_payload", freezing their
 * last valid data forever, under a reason string ("non_numeric_likes") that
 * is actively misleading for on-call debugging.
 *
 * This test currently FAILS (parse() throws InvalidPayload) and demonstrates
 * the gap. Do not "fix" it without the reviewer's agreement: whether the
 * intended behaviour is to accept it (e.g. store as string/float) or to
 * reject it with a clearer, dedicated reason ("likes_too_large") is a
 * product decision, not just a bug fix.
 */
class UpstreamParsingGapTest extends TestCase
{
    public function test_a_likes_value_larger_than_php_int_max_is_still_accepted(): void
    {
        // 9223372036854775808 == PHP_INT_MAX + 1 (2^63): a syntactically
        // valid, non-negative JSON integer that overflows a 64-bit PHP int.
        $body = '{"profile":{"likes":9223372036854775808},"revision":11}';

        $parsed = (new ProfilePayloadParser())->parse($body);

        $this->assertGreaterThan(
            0,
            $parsed->likes,
            'a huge but valid non-negative likes count must not be rejected as "non_numeric_likes"'
        );
    }
}
