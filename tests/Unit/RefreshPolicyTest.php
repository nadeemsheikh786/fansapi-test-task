<?php

use App\Refresh\RefreshPolicy;

it('picks the refresh interval from the like count', function (?int $likes, int $hours) {
    expect((new RefreshPolicy)->intervalFor($likes)->totalHours)->toBe((float) $hours);
})->with([
    'just under the threshold' => [99_999, 72],
    'exactly the threshold' => [100_000, 72],
    'just over the threshold' => [100_001, 24],
    'never fetched' => [null, 72],
    'zero likes' => [0, 72],
]);

it('backs off further after each failed cycle and stops at the slow interval', function () {
    $policy = new RefreshPolicy;

    expect($policy->failureInterval(1)->totalHours)->toBe(1.0)
        ->and($policy->failureInterval(2)->totalHours)->toBe(2.0)
        ->and($policy->failureInterval(4)->totalHours)->toBe(8.0)
        ->and($policy->failureInterval(10)->totalHours)->toBe(72.0);
});
