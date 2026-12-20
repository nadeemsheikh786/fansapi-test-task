<?php

use App\Models\Profile;
use App\Refresh\Legacy\LegacyRefreshHandler;
use App\Upstream\UpstreamResponse;

/**
 * The reproduction, kept alive. These tests assert the broken values on
 * purpose. If one of them starts to fail, the legacy handler no longer shows
 * the incident and the evidence in docs/evidence stops being reproducible.
 */
pest()->group('legacy');

function brokenHandler(): LegacyRefreshHandler
{
    return new LegacyRefreshHandler;
}

function profileAtIncidentState(): Profile
{
    return Profile::factory()->fetched(likes: 120_000, revision: 10)->create([
        'username' => 'madison420ivy',
    ]);
}

it('erases the like count when the upstream moves to the nested format', function () {
    $profile = profileAtIncidentState();

    brokenHandler()->handle($profile, UpstreamResponse::http(200, upstreamFixture('nested_ok.json')));

    $profile->refresh();

    expect($profile->likes_count)->toBe(0)
        ->and($profile->last_attempt_outcome)->toBe('success');
});

it('stores a failed request as a successful refresh with zero likes', function (int $status) {
    $profile = profileAtIncidentState();

    brokenHandler()->handle($profile, UpstreamResponse::http($status, ''));

    $profile->refresh();

    expect($profile->likes_count)->toBe(0)
        ->and($profile->last_attempt_outcome)->toBe('success')
        ->and($profile->last_success_at->isToday())->toBeTrue();
})->with([
    'rate limited' => [429],
    'server error' => [500],
]);

it('lets an older response overwrite a newer one', function () {
    $profile = profileAtIncidentState();

    brokenHandler()->handle($profile, UpstreamResponse::http(200, upstreamFixture('nested_ok.json')));
    brokenHandler()->handle($profile, UpstreamResponse::http(200, upstreamFixture('legacy_ok.json')));

    $profile->refresh();

    expect($profile->likes_count)->toBe(120_000)
        ->and($profile->upstream_revision)->toBe(10);
});
