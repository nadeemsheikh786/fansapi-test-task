<?php

use App\Models\Profile;
use App\Refresh\Legacy\LegacyRefreshHandler;
use App\Upstream\UpstreamResponse;

/**
 * These tests describe what the refresh must do. They run the handler that was
 * live during the incident, so they fail. Phase 4 points them at the fixed
 * handler; the broken values stay covered by LegacyBehaviourTest.
 */
function exampleProfile(): Profile
{
    return Profile::factory()->fetched(likes: 120_000, revision: 10)->create([
        'username' => 'madison420ivy',
    ]);
}

it('keeps the likes from the nested response format', function () {
    $profile = exampleProfile();

    (new LegacyRefreshHandler)->handle(
        $profile,
        UpstreamResponse::http(200, upstreamFixture('nested_ok.json')),
    );

    expect($profile->fresh()->likes_count)->toBe(121_000);
});

it('keeps the stored likes when the upstream returns 500 with an empty body', function () {
    $profile = exampleProfile();

    (new LegacyRefreshHandler)->handle($profile, UpstreamResponse::http(500, ''));

    $profile->refresh();

    expect($profile->likes_count)->toBe(120_000)
        ->and($profile->last_attempt_outcome)->not->toBe('success');
});

it('keeps the stored likes when the upstream returns 429 without Retry-After', function () {
    $profile = exampleProfile();

    (new LegacyRefreshHandler)->handle($profile, UpstreamResponse::http(429, ''));

    $profile->refresh();

    expect($profile->likes_count)->toBe(120_000)
        ->and($profile->last_attempt_outcome)->not->toBe('success');
});

it('ignores a response that carries an older revision', function () {
    $profile = exampleProfile();
    $handler = new LegacyRefreshHandler;

    $handler->handle($profile, UpstreamResponse::http(200, upstreamFixture('nested_ok.json')));
    $handler->handle($profile, UpstreamResponse::http(200, upstreamFixture('legacy_ok.json')));

    expect($profile->fresh()->likes_count)->toBe(121_000);
});

