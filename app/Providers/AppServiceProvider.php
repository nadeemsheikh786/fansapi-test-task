<?php

namespace App\Providers;

use App\Logging\RefreshLogger;
use App\Refresh\Backoff;
use App\Refresh\Legacy\LegacyRefreshHandler;
use App\Refresh\Legacy\SleepingUpstreamCaller;
use App\Refresh\RefreshHandler;
use App\Refresh\ValidatingRefreshHandler;
use App\Support\StateStore;
use App\Upstream\FakeUpstreamSource;
use App\Upstream\HttpProfileSource;
use App\Upstream\ProfileSource;
use Illuminate\Support\ServiceProvider;
use Random\Randomizer;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(StateStore::class, fn () => StateStore::make());
        $this->app->singleton(RefreshLogger::class);
        $this->app->singleton(Randomizer::class, fn () => new Randomizer);

        $this->app->bind(ProfileSource::class, function ($app) {
            $source = config('refresh.source') === 'http'
                ? $app->make(HttpProfileSource::class)
                : $app->make(FakeUpstreamSource::class);

            // The old pipeline retried inside the worker. Keep that paired
            // with the old handler, so one switch replays the whole incident.
            return config('refresh.handler') === 'legacy'
                ? new SleepingUpstreamCaller($source)
                : $source;
        });

        // The broken handler stays reachable so the incident can be replayed.
        $this->app->bind(RefreshHandler::class, fn ($app) => config('refresh.handler') === 'legacy'
            ? $app->make(LegacyRefreshHandler::class)
            : $app->make(ValidatingRefreshHandler::class));

        $this->app->bind(Backoff::class, fn ($app) => new Backoff($app->make(Randomizer::class)));
    }

    public function boot(): void
    {
        //
    }
}
