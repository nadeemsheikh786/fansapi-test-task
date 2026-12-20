<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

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
