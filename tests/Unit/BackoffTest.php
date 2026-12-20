<?php

use App\Refresh\Backoff;
use Random\Engine\Mt19937;
use Random\Randomizer;

it('keeps every delay inside the exponential ceiling', function () {
    $backoff = new Backoff(new Randomizer(new Mt19937(42)));

    foreach (range(1, 12) as $attempt) {
        $ceiling = min(
            config('refresh.backoff.cap_s'),
            config('refresh.backoff.base_s') * (2 ** $attempt),
        );

        foreach (range(1, 50) as $ignored) {
            $delay = $backoff->delay($attempt);

            expect($delay)->toBeGreaterThanOrEqual(1)
                ->and($delay)->toBeLessThanOrEqual($ceiling);
        }
    }
});

it('never returns a delay under one second', function () {
    $backoff = new Backoff(new Randomizer(new Mt19937(7)));

    expect($backoff->delay(0))->toBeGreaterThanOrEqual(1);
});

it('repeats the same delays for the same seed', function () {
    $first = new Backoff(new Randomizer(new Mt19937(99)));
    $second = new Backoff(new Randomizer(new Mt19937(99)));

    $delays = fn (Backoff $backoff) => array_map(fn ($n) => $backoff->delay($n), range(1, 10));

    expect($delays($first))->toBe($delays($second));
});

it('stops growing at the cap', function () {
    $backoff = new Backoff(new Randomizer(new Mt19937(1)));

    expect($backoff->ceiling(30))->toBe(config('refresh.backoff.cap_s'));
});
