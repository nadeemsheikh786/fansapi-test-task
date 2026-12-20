<?php

namespace App\Refresh;

use App\Logging\RefreshLogger;
use App\Support\StateStore;

/**
 * How long an account must wait after a 429. The value lives in the state
 * store with a lifetime, so a rate limit costs no database write and clears
 * itself.
 */
class AccountCooldown
{
    public function __construct(
        private readonly StateStore $state,
        private readonly RefreshLogger $log,
    ) {}

    public function start(int $accountId, int $seconds): int
    {
        $seconds = max(1, min($seconds, config('refresh.rate_limit.max_cooldown_s')));
        $until = time() + $seconds;

        $this->state->deadline($this->key($accountId), $until);
        $this->state->put($this->flagKey($accountId), 1, $seconds + 300);

        $this->log->event('account.cooldown.started', [
            'account_id' => $accountId,
            'delay_s' => $seconds,
            'cooldown_until' => $until,
        ], 'warning');

        return $until;
    }

    public function secondsLeft(int $accountId): int
    {
        return $this->state->secondsLeft($this->key($accountId));
    }

    public function active(int $accountId): bool
    {
        return $this->secondsLeft($accountId) > 0;
    }

    /**
     * Report once, on the first attempt that passes the gate again. Without
     * the flag the recovery moment is invisible in the logs.
     */
    public function reportRecovery(int $accountId): void
    {
        if ($this->state->get($this->flagKey($accountId)) === null) {
            return;
        }

        $this->state->forget($this->flagKey($accountId));

        $this->log->event('account.cooldown.cleared', ['account_id' => $accountId]);
    }

    public function clear(int $accountId): void
    {
        $this->state->forget($this->key($accountId));
    }

    private function key(int $accountId): string
    {
        return "refresh:account:{$accountId}:cooldown_until";
    }

    private function flagKey(int $accountId): string
    {
        return "refresh:account:{$accountId}:cooldown_seen";
    }
}
