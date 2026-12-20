<?php

/**
 * The timeouts only protect the system in one order. This test stops a later
 * change to one number from breaking the whole chain in silence.
 */
it('keeps the timeout chain in the right order', function () {
    $http = config('refresh.http.timeout');
    $connect = config('refresh.http.connect_timeout');
    $job = config('refresh.job.timeout');
    $horizon = config('refresh.horizon_timeout');
    $retryAfter = config('refresh.queue_retry_after');
    $overlap = config('refresh.job.overlap_expire_seconds');

    expect($connect)->toBeLessThan($http)
        ->and($http)->toBeLessThan($job)
        ->and($job)->toBeLessThanOrEqual($horizon)
        ->and($horizon)->toBeLessThan($retryAfter)
        ->and($retryAfter)->toBeLessThan($overlap);
});

it('gives up on retries before the stale pending rule takes the profile back', function () {
    expect(config('refresh.job.retry_until_minutes'))
        ->toBeLessThan(config('refresh.pending_stale_after_minutes'));
});

it('matches the Horizon supervisor to the job timeout', function () {
    $supervisor = config('horizon.defaults.refresh');

    expect($supervisor['queue'])->toBe([config('refresh.job.queue')])
        ->and($supervisor['timeout'])->toBe(config('refresh.horizon_timeout'))
        ->and($supervisor['tries'])->toBe(0);
});
