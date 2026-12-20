<?php

namespace App\Jobs\Middleware;

use App\Logging\RefreshLogger;
use App\Models\Account;
use App\Refresh\AccountConcurrency;
use App\Refresh\AccountCooldown;
use Closure;

/**
 * Keep one account from taking the whole worker pool.
 *
 * A job of an account in cooldown goes back to the queue with a delay and
 * makes no upstream call, so it waits in the delayed set instead of holding a
 * worker. A job of a busy account waits for a free slot the same way. Both
 * paths leave the workers free for the other accounts.
 */
class AccountGate
{
    public function __construct(
        private readonly AccountCooldown $cooldown,
        private readonly AccountConcurrency $concurrency,
        private readonly RefreshLogger $log,
    ) {}

    public function handle(object $job, Closure $next): void
    {
        $accountId = $job->accountId;

        if ($accountId === null) {
            return;
        }

        // Off only for the workload run that reproduces the queue problem.
        if (! config('refresh.isolation_enabled')) {
            $next($job);

            return;
        }

        $waiting = $this->cooldown->secondsLeft($accountId);

        if ($waiting > 0) {
            // A small spread stops every waiting job of the account from
            // returning in the same second.
            $delay = $waiting + random_int(0, 3);

            $this->log->event('refresh.released', [
                'reason' => 'account_cooldown',
                'delay_s' => $delay,
            ]);

            $job->release($delay);

            return;
        }

        $maxConcurrency = Account::query()->where('id', $accountId)->value('max_concurrency') ?? 2;

        $ran = $this->concurrency->run($accountId, (int) $maxConcurrency, fn () => $next($job));

        if (! $ran) {
            $delay = random_int(1, 5);

            $this->log->event('refresh.released', [
                'reason' => 'account_concurrency_full',
                'delay_s' => $delay,
            ]);

            $job->release($delay);
        }
    }
}
