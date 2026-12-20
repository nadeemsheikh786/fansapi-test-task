<?php

namespace App\Providers;

use App\Support\StateStore;
use App\Upstream\FakeUpstreamSource;
use App\Upstream\HttpProfileSource;
use App\Upstream\ProfileSource;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(StateStore::class, fn () => StateStore::make());

        $this->app->bind(ProfileSource::class, fn ($app) => config('refresh.source') === 'http'
            ? $app->make(HttpProfileSource::class)
            : $app->make(FakeUpstreamSource::class));
    }

    public function boot(): void
    {
        //
    }
}
