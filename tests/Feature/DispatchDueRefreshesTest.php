<?php

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use App\Refresh\AccountCooldown;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();

    $this->account = Account::factory()->create();
});

it('dispatches only the profiles that are due', function () {
    $due = Profile::factory()->create([
        'account_id' => $this->account->id,
        'next_refresh_at' => now()->subMinute(),
    ]);

    Profile::factory()->create([
        'account_id' => $this->account->id,
        'next_refresh_at' => now()->addHour(),
    ]);

    $this->artisan('profiles:dispatch-due')->assertSuccessful();

    Queue::assertPushed(RefreshProfileJob::class, 1);

    expect($due->fresh()->refresh_pending_since)->not->toBeNull();
});

it('does not dispatch a profile that is already pending', function () {
    Profile::factory()->create([
        'account_id' => $this->account->id,
        'next_refresh_at' => now()->subMinute(),
        'refresh_pending_since' => now()->subMinutes(5),
    ]);

    $this->artisan('profiles:dispatch-due')->assertSuccessful();

    Queue::assertNothingPushed();
});

it('takes back a profile whose job was lost', function () {
    $stale = config('refresh.pending_stale_after_minutes');

    $profile = Profile::factory()->create([
        'account_id' => $this->account->id,
        'next_refresh_at' => now()->subMinute(),
        'refresh_pending_since' => now()->subMinutes($stale + 5),
    ]);

    $this->artisan('profiles:dispatch-due')->assertSuccessful();

    Queue::assertPushed(RefreshProfileJob::class, 1);

    expect($profile->fresh()->refresh_pending_since->isToday())->toBeTrue();
});

it('caps how many jobs one account may add in a single tick', function () {
    config(['refresh.dispatch.per_account_per_tick' => 2]);

    Profile::factory()->count(5)->create([
        'account_id' => $this->account->id,
        'next_refresh_at' => now()->subMinute(),
    ]);

    $this->artisan('profiles:dispatch-due')->assertSuccessful();

    Queue::assertPushed(RefreshProfileJob::class, 2);
});

it('shares a tick between accounts instead of letting one fill it', function () {
    config(['refresh.dispatch.per_account_per_tick' => 2]);

    $other = Account::factory()->create();

    Profile::factory()->count(10)->create([
        'account_id' => $this->account->id,
        'next_refresh_at' => now()->subMinute(),
    ]);

    Profile::factory()->count(2)->create([
        'account_id' => $other->id,
        'next_refresh_at' => now()->subMinute(),
    ]);

    $this->artisan('profiles:dispatch-due')->assertSuccessful();

    Queue::assertPushed(RefreshProfileJob::class, 4);

    expect(Profile::whereNotNull('refresh_pending_since')->where('account_id', $other->id)->count())->toBe(2);
});

it('skips an account that is in cooldown', function () {
    Profile::factory()->count(3)->create([
        'account_id' => $this->account->id,
        'next_refresh_at' => now()->subMinute(),
    ]);

    app(AccountCooldown::class)->start($this->account->id, 60);

    $this->artisan('profiles:dispatch-due')->assertSuccessful();

    Queue::assertNothingPushed();

    expect(Profile::whereNotNull('refresh_pending_since')->count())->toBe(0);
});

it('dispatches nothing while writes are turned off', function () {
    config(['refresh.writes_enabled' => false]);

    Profile::factory()->create([
        'account_id' => $this->account->id,
        'next_refresh_at' => now()->subMinute(),
    ]);

    $this->artisan('profiles:dispatch-due')->assertSuccessful();

    Queue::assertNothingPushed();
});
