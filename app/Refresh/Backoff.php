<?php

namespace App\Refresh;

use Random\Randomizer;

/**
 * Full jitter: a delay anywhere between 1 second and the exponential ceiling.
 * Without jitter every job of a rate limited account wakes up at the same
 * moment and the upstream is hit by the same burst again.
 *
 * The random source is injected, so a test can reproduce exact delays.
 */
class Backoff
{
    public function __construct(private readonly Randomizer $randomizer) {}

    public function delay(int $attempt): int
    {
        return $this->jitter($this->ceiling($attempt));
    }

    /** A delay anywhere in [1, ceiling]. */
    public function jitter(int $ceiling): int
    {
        return $this->randomizer->getInt(1, (int) max(1, $ceiling));
    }

    public function ceiling(int $attempt): int
    {
        $config = config('refresh.backoff');
        $ceiling = $config['base_s'] * (2 ** max(0, $attempt));

        return (int) max(1, min($config['cap_s'], $ceiling));
    }
}
