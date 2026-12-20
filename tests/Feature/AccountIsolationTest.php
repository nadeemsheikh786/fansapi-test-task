<?php

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Refresh\AccountConcurrency;
use App\Refresh\AccountCooldown;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * One busy account must not stop the others. A job of an account in cooldown
 * goes back to the queue without calling the upstream, so it waits in the
 * delayed set instead of holding a worker.
 */
beforeEach(function () {
    useDatabaseQueue();
    config(['refresh.source' => 'http']);

    Http::fake(fn () => Http::response(upstreamFixture('nested_ok.json'), 200));
});

it('lets a healthy account through while another account waits out a cooldown', function () {
    $noisy = Account::factory()->create(['name' => 'Noisy']);
    $healthy = Account::factory()->create(['name' => 'Healthy']);

    $blocked = Profile::factory()->fetched(likes: 120_000, revision: 10)
        ->create(['account_id' => $noisy->id, 'username' => 'madison420ivy', 'refresh_pending_since' => now()]);

    $other = Profile::factory()
        ->create(['account_id' => $healthy->id, 'username' => 'healthy_creator', 'refresh_pending_since' => now()]);

    app(AccountCooldown::class)->start($noisy->id, 60);

    RefreshProfileJob::dispatch($blocked->id);
    RefreshProfileJob::dispatch($other->id);

    workRefreshQueue(2);

    expect(Http::recorded())->toHaveCount(1)
        ->and($other->fresh()->likes_count)->toBe(121_000)
        ->and($blocked->fresh()->likes_count)->toBe(120_000)
        ->and(RefreshAttempt::where('account_id', $noisy->id)->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(1);
});

it('makes no upstream call at all while an account is in cooldown', function () {
    $account = Account::factory()->create();
    $profile = Profile::factory()->create(['account_id' => $account->id, 'refresh_pending_since' => now()]);

    app(AccountCooldown::class)->start($account->id, 120);

    RefreshProfileJob::dispatch($profile->id);
    workRefreshQueue(3);

    Http::assertSentCount(0);

    expect(DB::table('jobs')->count())->toBe(1)
        ->and(RefreshAttempt::count())->toBe(0);
});

it('caps how many workers one account may hold at the same time', function () {
    $account = Account::factory()->create(['max_concurrency' => 1]);
    $first = Profile::factory()->create(['account_id' => $account->id]);
    $second = Profile::factory()->create(['account_id' => $account->id]);

    $concurrency = app(AccountConcurrency::class);
    $inner = null;

    $outer = $concurrency->run($account->id, 1, function () use ($concurrency, $account, &$inner) {
        $inner = $concurrency->run($account->id, 1, fn () => null);
    });

    expect($outer)->toBeTrue()
        ->and($inner)->toBeFalse()
        ->and($concurrency->run($account->id, 1, fn () => null))->toBeTrue();

    expect([$first->id, $second->id])->toHaveCount(2);
});

it('reports when an account leaves its cooldown', function () {
    $account = Account::factory()->create();
    $cooldown = app(AccountCooldown::class);

    $cooldown->start($account->id, 30);

    expect($cooldown->active($account->id))->toBeTrue();

    $cooldown->clear($account->id);

    expect($cooldown->active($account->id))->toBeFalse();
});
