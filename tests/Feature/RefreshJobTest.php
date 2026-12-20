<?php

use App\Jobs\RefreshProfileJob;
use App\Logging\RefreshLogger;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Refresh\AccountCooldown;
use App\Refresh\RefreshAttemptRecorder;
use App\Refresh\RefreshHandler;
use App\Upstream\ProfileSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * The job driven by a real worker in this process, so releases, delays and
 * failures behave as they do on a worker host.
 */
beforeEach(function () {
    useDatabaseQueue();
    config(['refresh.source' => 'http']);

    $this->account = Account::factory()->create(['api_token' => 'local-test-token', 'max_concurrency' => 2]);

    $this->profile = Profile::factory()->fetched(likes: 120_000, revision: 10)->create([
        'account_id' => $this->account->id,
        'username' => 'madison420ivy',
        'refresh_pending_since' => now(),
    ]);
});

function queuedJob(): ?object
{
    return DB::table('jobs')->first();
}

function secondsUntilRetry(): int
{
    return (int) (queuedJob()->available_at - now()->getTimestamp());
}

it('stores the nested format and clears the pending mark', function () {
    Http::fake(fn () => Http::response(upstreamFixture('nested_ok.json'), 200));

    RefreshProfileJob::dispatch($this->profile->id);
    workRefreshQueue();

    $this->profile->refresh();

    expect($this->profile->likes_count)->toBe(121_000)
        ->and($this->profile->refresh_pending_since)->toBeNull()
        ->and($this->profile->last_success_at)->not->toBeNull()
        ->and(queuedJob())->toBeNull();

    $attempt = RefreshAttempt::first();

    expect($attempt->outcome)->toBe('success')
        ->and($attempt->response_format)->toBe('nested')
        ->and($attempt->revision)->toBe(11)
        ->and($attempt->attempt_no)->toBe(1);
});

it('keeps the data and retries after a 500 with an empty body', function () {
    Http::fake(fn () => Http::response('', 500));

    RefreshProfileJob::dispatch($this->profile->id);
    workRefreshQueue();

    $this->profile->refresh();

    expect($this->profile->likes_count)->toBe(120_000)
        ->and($this->profile->last_success_at->lt(now()->subHour()))->toBeTrue()
        ->and($this->profile->last_failure_code)->toBe('upstream_500_empty')
        ->and($this->profile->refresh_pending_since)->not->toBeNull()
        ->and(queuedJob())->not->toBeNull()
        ->and(secondsUntilRetry())->toBeGreaterThanOrEqual(1)
        ->and(secondsUntilRetry())->toBeLessThanOrEqual(config('refresh.backoff.base_s') * 2);
});

it('starts an account cooldown and retries after a 429 without Retry-After', function () {
    Http::fake(fn () => Http::response('', 429));

    RefreshProfileJob::dispatch($this->profile->id);
    workRefreshQueue();

    $cooldown = app(AccountCooldown::class);

    expect($this->profile->fresh()->likes_count)->toBe(120_000)
        ->and($cooldown->active($this->account->id))->toBeTrue()
        ->and($cooldown->secondsLeft($this->account->id))
        ->toBeLessThanOrEqual(config('refresh.rate_limit.default_cooldown_s'))
        ->and(queuedJob())->not->toBeNull();
});

it('obeys Retry-After when the upstream sends one', function () {
    Http::fake(fn () => Http::response('', 429, ['Retry-After' => '42']));

    RefreshProfileJob::dispatch($this->profile->id);
    workRefreshQueue();

    expect(app(AccountCooldown::class)->secondsLeft($this->account->id))
        ->toBeGreaterThan(38)
        ->toBeLessThanOrEqual(42);
});

it('fails the job without retrying when the body is malformed', function () {
    Http::fake(fn () => Http::response(upstreamFixture('nested_missing_likes.json'), 200));

    RefreshProfileJob::dispatch($this->profile->id);
    workRefreshQueue();

    $this->profile->refresh();

    expect($this->profile->likes_count)->toBe(120_000)
        ->and($this->profile->last_attempt_outcome)->toBe('malformed')
        ->and($this->profile->refresh_pending_since)->toBeNull()
        ->and(queuedJob())->toBeNull()
        ->and(DB::table('failed_jobs')->count())->toBe(1)
        ->and(Http::recorded())->toHaveCount(1);
});

it('gives up after the attempt budget and leaves the profile refreshable', function () {
    Http::fake(fn () => Http::response('', 503));

    RefreshProfileJob::dispatch($this->profile->id);

    $maxAttempts = config('refresh.job.max_upstream_attempts');

    foreach (range(1, $maxAttempts) as $ignored) {
        workRefreshQueue();
        $this->travel(2)->minutes();
    }

    $this->profile->refresh();

    expect(RefreshAttempt::count())->toBe($maxAttempts)
        ->and(DB::table('failed_jobs')->count())->toBe(1)
        ->and(queuedJob())->toBeNull()
        ->and($this->profile->likes_count)->toBe(120_000)
        ->and($this->profile->last_attempt_outcome)->toBe('transient_error')
        ->and($this->profile->consecutive_failures)->toBe(1)
        ->and($this->profile->refresh_pending_since)->toBeNull()
        ->and($this->profile->next_refresh_at->isFuture())->toBeTrue();
});

it('writes the same state when the same response is processed twice', function () {
    Http::fake(fn () => Http::response(upstreamFixture('nested_ok.json'), 200));

    RefreshProfileJob::dispatch($this->profile->id);
    workRefreshQueue();

    // A worker that was killed after the write leaves the job unacknowledged,
    // so the same payload runs again.
    (new RefreshProfileJob($this->profile->id))->handle(
        app(ProfileSource::class),
        app(RefreshHandler::class),
        app(RefreshAttemptRecorder::class),
        app(AccountCooldown::class),
        app(RefreshLogger::class),
    );

    $this->profile->refresh();

    expect($this->profile->likes_count)->toBe(121_000)
        ->and($this->profile->upstream_revision)->toBe(11)
        ->and(RefreshAttempt::count())->toBe(2)
        ->and(RefreshAttempt::pluck('outcome')->all())->toBe(['success', 'success']);
});

it('queues one job per profile even when it is dispatched twice', function () {
    Queue::fake();

    RefreshProfileJob::dispatch($this->profile->id);
    RefreshProfileJob::dispatch($this->profile->id);

    Queue::assertPushed(RefreshProfileJob::class, 1);
});
