<?php

namespace App\Providers;

use App\Services\RefreshSchedule;
use App\Upstream\FakeUpstreamClient;
use App\Upstream\HttpUpstreamClient;
use App\Upstream\RetryPolicy;
use App\Upstream\UpstreamClient;
use Illuminate\Support\ServiceProvider;

class FansApiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(UpstreamClient::class, function () {
            $cfg = config('fansapi.upstream');

            return $cfg['driver'] === 'http'
                ? new HttpUpstreamClient($cfg['base_url'], $cfg['token'], $cfg['connect_timeout'], $cfg['timeout'])
                : new FakeUpstreamClient($cfg['fake_latency_ms']);
        });

        $this->app->singleton(RetryPolicy::class, fn () => new RetryPolicy());

        $this->app->singleton(RefreshSchedule::class, fn () => new RefreshSchedule(
            config('fansapi.refresh.popular_threshold'),
            config('fansapi.refresh.popular_hours'),
            config('fansapi.refresh.default_hours'),
        ));
    }
}
