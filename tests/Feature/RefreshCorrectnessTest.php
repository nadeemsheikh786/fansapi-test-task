<?php

use App\Models\Profile;
use App\Refresh\Outcome;
use App\Refresh\RefreshHandler;
use App\Upstream\UpstreamResponse;

/**
 * The incident, case by case. Every test here failed against the handler that
 * was live; see docs/evidence/01-before-tests.txt and the git history.
 */
function exampleProfile(): Profile
{
    return Profile::factory()->fetched(likes: 120_000, revision: 10)->create([
        'username' => 'madison420ivy',
    ]);
}

function handler(): RefreshHandler
{
    return app(RefreshHandler::class);
}

it('keeps the likes from the nested response format', function () {
    $profile = exampleProfile();

    $result = handler()->handle($profile, UpstreamResponse::http(200, upstreamFixture('nested_ok.json')));

    $profile->refresh();

    expect($profile->likes_count)->toBe(121_000)
        ->and($profile->upstream_revision)->toBe(11)
        ->and($profile->last_attempt_outcome)->toBe('success')
        ->and($profile->last_success_at)->not->toBeNull()
        ->and($result->format)->toBe('nested');
});

it('still reads the old response format', function () {
    $profile = Profile::factory()->create(['username' => 'madison420ivy']);

    handler()->handle($profile, UpstreamResponse::http(200, upstreamFixture('legacy_ok.json')));

    $profile->refresh();

    expect($profile->likes_count)->toBe(120_000)
        ->and($profile->upstream_revision)->toBe(10);
});

it('keeps the stored likes when the upstream returns 500 with an empty body', function () {
    $profile = exampleProfile();
    $successBefore = $profile->last_success_at;

    $result = handler()->handle($profile, UpstreamResponse::http(500, ''));

    $profile->refresh();

    expect($profile->likes_count)->toBe(120_000)
        ->and($profile->last_attempt_outcome)->toBe('transient_error')
        ->and($profile->last_failure_code)->toBe('upstream_500_empty')
        ->and($profile->last_success_at->equalTo($successBefore))->toBeTrue()
        ->and($result->outcome)->toBe(Outcome::TransientError);
});

it('keeps the stored likes when the upstream returns 429 without Retry-After', function () {
    $profile = exampleProfile();

    $result = handler()->handle($profile, UpstreamResponse::http(429, ''));

    $profile->refresh();

    expect($profile->likes_count)->toBe(120_000)
        ->and($profile->last_attempt_outcome)->toBe('rate_limited')
        ->and($profile->last_failure_code)->toBe('upstream_429')
        ->and($result->retryDelaySeconds)->toBeGreaterThanOrEqual(1);
});

it('ignores a response that carries an older revision', function () {
    $profile = exampleProfile();

    handler()->handle($profile, UpstreamResponse::http(200, upstreamFixture('nested_ok.json')));
    $result = handler()->handle($profile, UpstreamResponse::http(200, upstreamFixture('legacy_ok.json')));

    $profile->refresh();

    expect($profile->likes_count)->toBe(121_000)
        ->and($profile->upstream_revision)->toBe(11)
        ->and($profile->last_attempt_outcome)->toBe('stale_ignored')
        ->and($result->outcome)->toBe(Outcome::StaleIgnored);
});

it('treats the same revision twice as a repeat, not as stale', function () {
    $profile = exampleProfile();

    handler()->handle($profile, UpstreamResponse::http(200, upstreamFixture('nested_ok.json')));
    $result = handler()->handle($profile, UpstreamResponse::http(200, upstreamFixture('nested_ok.json')));

    $profile->refresh();

    expect($profile->likes_count)->toBe(121_000)
        ->and($result->outcome)->toBe(Outcome::Success);
});

it('keeps the stored likes when the body cannot be read', function () {
    $profile = exampleProfile();

    $result = handler()->handle($profile, UpstreamResponse::http(200, upstreamFixture('nested_missing_likes.json')));

    $profile->refresh();

    expect($profile->likes_count)->toBe(120_000)
        ->and($profile->upstream_revision)->toBe(10)
        ->and($profile->last_attempt_outcome)->toBe('malformed')
        ->and($profile->last_failure_code)->toBe('malformed_missing_likes')
        ->and($result->outcome)->toBe(Outcome::Malformed);
});

it('never stores a missing like count as zero', function () {
    $profile = Profile::factory()->create();

    handler()->handle($profile, UpstreamResponse::http(200, upstreamFixture('nested_missing_likes.json')));

    expect($profile->fresh()->likes_count)->toBeNull();
});

it('sets the next refresh from the like count', function () {
    $profile = Profile::factory()->create(['username' => 'madison420ivy']);

    handler()->handle($profile, UpstreamResponse::http(200, upstreamFixture('nested_ok.json')));

    expect($profile->fresh()->next_refresh_at->diffInHours(now(), absolute: true))
        ->toEqualWithDelta(24, 1);
});

it('uses the slow interval for a profile under the threshold', function () {
    $profile = Profile::factory()->create(['username' => 'quiet_creator']);

    $body = json_encode(['profile' => ['likes' => 100_000], 'revision' => 3]);

    handler()->handle($profile, UpstreamResponse::http(200, $body));

    expect($profile->fresh()->next_refresh_at->diffInHours(now(), absolute: true))
        ->toEqualWithDelta(72, 1);
});
