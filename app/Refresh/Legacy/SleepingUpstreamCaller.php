<?php

namespace App\Refresh\Legacy;

use App\Models\Profile;
use App\Upstream\ProfileSource;
use App\Upstream\UpstreamResponse;

/**
 * What the old job did: retry inside the worker, the way Http::retry() does.
 *
 * The worker sleeps between tries, so one rate limited account holds its
 * worker process for the whole time. Every other account waits behind it, and
 * the oldest waiting job keeps getting older. This is the queue half of the
 * incident, and it is kept here only to reproduce it.
 */
class SleepingUpstreamCaller implements ProfileSource
{
    public function __construct(
        private readonly ProfileSource $inner,
        private readonly int $tries = 3,
        private readonly int $sleepMs = 200,
    ) {}

    public function fetch(Profile $profile): UpstreamResponse
    {
        $response = $this->inner->fetch($profile);

        for ($try = 2; $try <= $this->tries && $response->status !== 200; $try++) {
            usleep($this->sleepMs * 1000);

            $response = $this->inner->fetch($profile);
        }

        return $response;
    }
}
