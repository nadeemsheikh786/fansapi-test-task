<?php

namespace App\Refresh;

use App\Support\StateStore;
use Closure;

/**
 * A cap on how many workers one account may use at the same time.
 *
 * Each account owns a fixed set of named slots. A job takes a free slot, runs,
 * and gives it back. On Redis these locks are atomic, so a busy account cannot
 * take more than its share of the worker pool and starve the other accounts.
 */
class AccountConcurrency
{
    public function __construct(private readonly StateStore $state) {}

    /**
     * Run the callback with a slot held, or return false when all slots of the
     * account are busy. The lock lifetime is longer than the job timeout, so a
     * killed worker cannot leave a slot held forever.
     */
    public function run(int $accountId, int $maxConcurrency, Closure $callback): bool
    {
        $ttl = config('refresh.job.timeout') + 30;

        for ($slot = 0; $slot < max(1, $maxConcurrency); $slot++) {
            $lock = $this->state->lock("refresh:account:{$accountId}:slot:{$slot}", $ttl);

            if (! $lock->get()) {
                continue;
            }

            try {
                $callback();
            } finally {
                $lock->release();
            }

            return true;
        }

        return false;
    }
}
