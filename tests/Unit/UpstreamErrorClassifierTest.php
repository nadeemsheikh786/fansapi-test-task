<?php

use App\Refresh\Outcome;
use App\Refresh\UpstreamErrorClassifier;
use App\Upstream\UpstreamResponse;

beforeEach(function () {
    $this->classifier = new UpstreamErrorClassifier;
});

it('classifies an upstream status', function (int $status, string $body, Outcome $outcome, ?string $code) {
    $result = $this->classifier->classify(UpstreamResponse::http($status, $body));

    expect($result->outcome)->toBe($outcome)
        ->and($result->errorCode)->toBe($code);
})->with([
    'a valid answer' => [200, '{"likes":1,"revision":1}', Outcome::Success, null],
    'rate limited' => [429, '', Outcome::RateLimited, 'upstream_429'],
    'server error, empty body' => [500, '', Outcome::TransientError, 'upstream_500_empty'],
    'server error, with a body' => [500, 'oops', Outcome::TransientError, 'upstream_500'],
    'bad gateway' => [502, '', Outcome::TransientError, 'upstream_502_empty'],
    'service unavailable' => [503, '', Outcome::TransientError, 'upstream_503_empty'],
    'gateway timeout' => [504, '', Outcome::TransientError, 'upstream_504_empty'],
    'unauthorised' => [401, '', Outcome::PermanentError, 'auth'],
    'forbidden' => [403, '', Outcome::PermanentError, 'auth'],
    'not found' => [404, '', Outcome::PermanentError, 'not_found'],
    'gone' => [410, '', Outcome::PermanentError, 'not_found'],
    'another client error' => [422, '', Outcome::PermanentError, 'upstream_422'],
    'an unexpected status' => [301, '', Outcome::PermanentError, 'unexpected_status_301'],
]);

it('treats a connection failure as temporary', function () {
    $result = $this->classifier->classify(UpstreamResponse::transportError('timeout'));

    expect($result->outcome)->toBe(Outcome::TransientError)
        ->and($result->errorCode)->toBe('timeout');
});

it('treats an oversized body as malformed, not as data', function () {
    $result = $this->classifier->classify(
        UpstreamResponse::http(200, str_repeat('x', 100), [], 0, bodyTruncated: true),
    );

    expect($result->outcome)->toBe(Outcome::Malformed)
        ->and($result->errorCode)->toBe('body_too_large');
});

it('reads Retry-After as a number of seconds', function () {
    $result = $this->classifier->classify(
        UpstreamResponse::http(429, '', ['Retry-After' => '42']),
    );

    expect($result->retryAfterSeconds)->toBe(42);
});

it('reads Retry-After as a date', function () {
    $result = $this->classifier->classify(
        UpstreamResponse::http(429, '', ['Retry-After' => gmdate('D, d M Y H:i:s \G\M\T', time() + 30)]),
    );

    expect($result->retryAfterSeconds)->toBeGreaterThan(25)->toBeLessThanOrEqual(30);
});

it('reports no Retry-After when the header is absent', function () {
    $result = $this->classifier->classify(UpstreamResponse::http(429, ''));

    expect($result->retryAfterSeconds)->toBeNull();
});
