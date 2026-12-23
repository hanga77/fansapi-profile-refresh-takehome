<?php

namespace App\Upstream;

use App\Models\Profile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class HttpUpstreamClient implements UpstreamClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $token,
        private readonly int $connectTimeout,
        private readonly int $timeout,
    ) {
    }

    public function fetch(Profile $profile): UpstreamResponse
    {
        $started = hrtime(true);

        try {
            $request = Http::acceptJson()
                ->connectTimeout($this->connectTimeout)
                ->timeout($this->timeout);

            if ($this->token) {
                $request = $request->withToken($this->token);
            }

            // No automatic retries here: the job decides, per failure kind.
            $response = $request->get(rtrim($this->baseUrl, '/').'/'.rawurlencode($profile->username));
        } catch (ConnectionException $e) {
            return UpstreamResponse::timeout(class_basename($e), $this->elapsed($started));
        }

        return new UpstreamResponse(
            status: $response->status(),
            body: $response->body(),
            retryAfter: $response->header('Retry-After') ?: null,
            durationMs: $this->elapsed($started),
        );
    }

    private function elapsed(int $started): int
    {
        return (int) ((hrtime(true) - $started) / 1_000_000);
    }
}
