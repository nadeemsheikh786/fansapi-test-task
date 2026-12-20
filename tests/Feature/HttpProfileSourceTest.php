<?php

use App\Models\Account;
use App\Models\Profile;
use App\Upstream\HttpProfileSource;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->account = Account::factory()->create(['api_token' => 'token-for-this-account']);
    $this->profile = Profile::factory()->create([
        'account_id' => $this->account->id,
        'username' => 'madison420ivy',
    ]);
    $this->source = new HttpProfileSource;
});

it('calls the configured address with the token of the account', function () {
    Http::fake(fn () => Http::response(upstreamFixture('nested_ok.json'), 200));

    $this->source->fetch($this->profile);

    Http::assertSent(function (Request $request) {
        return $request->url() === 'http://127.0.0.1:8081/_upstream/profiles/madison420ivy'
            && $request->hasHeader('Authorization', 'Bearer token-for-this-account');
    });
});

it('returns the status and the body without throwing', function () {
    Http::fake(fn () => Http::response('', 429, ['Retry-After' => '30']));

    $response = $this->source->fetch($this->profile);

    expect($response->status)->toBe(429)
        ->and($response->body)->toBe('')
        ->and($response->header('retry-after'))->toBe('30')
        ->and($response->failedToConnect())->toBeFalse();
});

it('reports a connection failure instead of raising it', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

    $response = $this->source->fetch($this->profile);

    expect($response->failedToConnect())->toBeTrue()
        ->and($response->transportError)->toBe('timeout')
        ->and($response->status)->toBeNull();
});

it('stops reading a body that passes the size limit', function () {
    config(['refresh.http.max_body_bytes' => 64]);

    Http::fake(fn () => Http::response(str_repeat('a', 4096), 200));

    $response = $this->source->fetch($this->profile);

    expect($response->bodyTruncated)->toBeTrue()
        ->and(strlen($response->body))->toBe(64);
});

it('leaves a body under the limit untouched', function () {
    $body = upstreamFixture('nested_ok.json');

    Http::fake(fn () => Http::response($body, 200));

    $response = $this->source->fetch($this->profile);

    expect($response->bodyTruncated)->toBeFalse()
        ->and($response->body)->toBe($body);
});
