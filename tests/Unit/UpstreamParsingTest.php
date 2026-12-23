<?php

namespace Tests\Unit;

use App\Upstream\FailureKind;
use App\Upstream\InvalidPayload;
use App\Upstream\ProfilePayloadParser;
use App\Upstream\ResponseClassifier;
use App\Upstream\RetryPolicy;
use App\Upstream\UpstreamResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UpstreamParsingTest extends TestCase
{
    public function test_both_formats(): void
    {
        $parser = new ProfilePayloadParser();

        $old = $parser->parse('{"likes":120000,"revision":10}');
        $this->assertSame([120000, 10, 'top_level'], [$old->likes, $old->revision, $old->format]);

        $new = $parser->parse('{"profile":{"likes":121000},"revision":11}');
        $this->assertSame([121000, 11, 'nested'], [$new->likes, $new->revision, $new->format]);
    }

    public static function rejected(): array
    {
        return [
            ['{"revision":11}', 'missing_likes'],
            ['{"profile":{},"revision":11}', 'missing_likes'],
            ['{"likes":-1,"revision":1}', 'negative_likes'],
            ['{"likes":"120000","revision":1}', 'non_numeric_likes'],
            ['{"likes":1.5,"revision":1}', 'non_numeric_likes'],
            ['{"likes":null,"revision":1}', 'non_numeric_likes'],
            ['{"likes":5}', 'invalid_revision'],
            ['not json', 'malformed_json'],
            ['', 'empty_body'],
        ];
    }

    #[DataProvider('rejected')]
    public function test_rejects_invalid_bodies(string $body, string $reason): void
    {
        try {
            (new ProfilePayloadParser())->parse($body);
            $this->fail('expected InvalidPayload');
        } catch (InvalidPayload $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    public function test_classification(): void
    {
        $c = new ResponseClassifier();
        $this->assertSame(FailureKind::RateLimited, $c->classify(new UpstreamResponse(429)));
        $this->assertSame(FailureKind::Transient, $c->classify(new UpstreamResponse(500, '')));
        $this->assertSame(FailureKind::Transient, $c->classify(new UpstreamResponse(503)));
        $this->assertSame(FailureKind::Timeout, $c->classify(UpstreamResponse::timeout('ConnectionException')));
        $this->assertSame(FailureKind::Permanent, $c->classify(new UpstreamResponse(404)));
        $this->assertSame(FailureKind::Permanent, $c->classify(new UpstreamResponse(401)));
        $this->assertNull($c->classify(new UpstreamResponse(200, '{}')));
        $this->assertNull($c->retryAfterSeconds(new UpstreamResponse(429)));
        $this->assertSame(30, $c->retryAfterSeconds(new UpstreamResponse(429, '', '30')));
    }

    public function test_retry_policy(): void
    {
        $max = new RetryPolicy(random: fn (int $a, int $b) => $b);
        $this->assertSame(5, $max->delaySeconds(FailureKind::RateLimited, 1));
        $this->assertSame(40, $max->delaySeconds(FailureKind::RateLimited, 4));
        $this->assertSame(300, $max->delaySeconds(FailureKind::RateLimited, 20));
        $this->assertSame(33, $max->delaySeconds(FailureKind::RateLimited, 1, 30));
        $this->assertTrue($max->shouldRetry(FailureKind::RateLimited, 7));
        $this->assertFalse($max->shouldRetry(FailureKind::RateLimited, 8));
        $this->assertFalse($max->shouldRetry(FailureKind::Invalid, 1));
        $this->assertFalse($max->shouldRetry(FailureKind::Permanent, 1));

        // Randomized: a burst of 429s does not all come back at the same second.
        $real = new RetryPolicy();
        $delays = array_map(fn () => $real->delaySeconds(FailureKind::RateLimited, 3), range(1, 50));
        $this->assertGreaterThan(3, count(array_unique($delays)));
        $this->assertGreaterThanOrEqual(10, min($delays));
        $this->assertLessThanOrEqual(20, max($delays));
    }
}
