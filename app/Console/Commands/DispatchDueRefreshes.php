<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfileJob;
use App\Logging\RefreshLogger;
use App\Models\Profile;
use App\Refresh\AccountCooldown;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Put the profiles that are due on the queue.
 *
 * Three rules keep one busy account from filling the queue ahead of everyone
 * else: accounts in cooldown are skipped, every account has a cap per tick,
 * and each profile is claimed with a conditional update before its job is
 * dispatched, so two ticks cannot queue the same profile twice.
 */
class DispatchDueRefreshes extends Command
{
    protected $signature = 'profiles:dispatch-due {--limit= : stop after this many jobs}';

    protected $description = 'Dispatch a refresh job for every profile that is due';

    public function handle(AccountCooldown $cooldown, RefreshLogger $log): int
    {
        if (! config('refresh.writes_enabled')) {
            $log->event('refresh.dispatch.disabled', [], 'warning');
            $this->components->warn('Refresh writes are turned off. Nothing was dispatched.');

            return self::SUCCESS;
        }

        $now = now();
        $staleBefore = $now->copy()->subMinutes(config('refresh.pending_stale_after_minutes'));
        $isolation = (bool) config('refresh.isolation_enabled');
        $perAccount = $isolation
            ? (int) config('refresh.dispatch.per_account_per_tick')
            : PHP_INT_MAX;
        $limit = $this->option('limit') === null ? PHP_INT_MAX : (int) $this->option('limit');

        $perAccountCounts = [];
        $skippedAccounts = [];
        $dispatched = 0;

        Profile::query()
            ->select(['id', 'account_id'])
            ->where('next_refresh_at', '<=', $now)
            ->where(fn ($query) => $query
                ->whereNull('refresh_pending_since')
                ->orWhere('refresh_pending_since', '<', $staleBefore))
            ->chunkById((int) config('refresh.dispatch.chunk'), function ($profiles) use (
                $cooldown, $log, $now, $staleBefore, $perAccount, $limit, $isolation,
                &$perAccountCounts, &$skippedAccounts, &$dispatched
            ) {
                foreach ($profiles as $profile) {
                    if ($dispatched >= $limit) {
                        return false;
                    }

                    $accountId = (int) $profile->account_id;

                    if ($isolation && $cooldown->active($accountId)) {
                        $skippedAccounts[$accountId] = ($skippedAccounts[$accountId] ?? 0) + 1;

                        continue;
                    }

                    if (($perAccountCounts[$accountId] ?? 0) >= $perAccount) {
                        continue;
                    }

                    if (! $this->claim((int) $profile->id, $now, $staleBefore)) {
                        continue;
                    }

                    $perAccountCounts[$accountId] = ($perAccountCounts[$accountId] ?? 0) + 1;
                    $dispatched++;

                    RefreshProfileJob::dispatch((int) $profile->id);

                    $log->event('refresh.dispatched', [
                        'profile_id' => (int) $profile->id,
                        'account_id' => $accountId,
                    ]);
                }

                return true;
            });

        foreach ($skippedAccounts as $accountId => $count) {
            $log->event('refresh.dispatch.skipped_account', [
                'account_id' => $accountId,
                'profiles' => $count,
                'reason' => 'account_cooldown',
            ]);
        }

        $this->components->info("Dispatched {$dispatched} refresh jobs.");

        return self::SUCCESS;
    }

    /**
     * Claim the profile with a conditional update. Only the tick that changes
     * the row dispatches a job, so a slow tick cannot queue a duplicate.
     */
    private function claim(int $profileId, \DateTimeInterface $now, \DateTimeInterface $staleBefore): bool
    {
        return DB::table('profiles')
            ->where('id', $profileId)
            ->where(fn ($query) => $query
                ->whereNull('refresh_pending_since')
                ->orWhere('refresh_pending_since', '<', $staleBefore))
            ->update(['refresh_pending_since' => $now, 'updated_at' => $now]) === 1;
    }
}
