<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Unit');

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/**
 * Read a stored upstream body. The fixtures are the only place where response
 * shapes are written down, so tests and documentation cannot drift apart.
 */
function upstreamFixture(string $name): string
{
    $path = __DIR__.'/Fixtures/upstream/'.$name;

    if (! is_file($path)) {
        throw new InvalidArgumentException("Unknown fixture [{$name}].");
    }

    return file_get_contents($path);
}

/**
 * Run the real queue worker in this process. Releases, delays and failures
 * then behave as they do on a worker host, without starting one.
 */
function workRefreshQueue(int $times = 1): void
{
    for ($i = 0; $i < $times; $i++) {
        Artisan::call('queue:work', [
            '--once' => true,
            '--queue' => config('refresh.job.queue'),
            '--tries' => 0,
        ]);
    }
}

function useDatabaseQueue(): void
{
    config(['queue.default' => 'database']);
}
