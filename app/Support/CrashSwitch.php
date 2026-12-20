<?php

namespace App\Support;

/**
 * Stop a worker dead after a write, so the job is never acknowledged. Only
 * workload:crash-replay arms it, and it does nothing outside a local run.
 */
class CrashSwitch
{
    public function __construct(private readonly StateStore $state) {}

    public function arm(int $profileId): void
    {
        $this->state->put($this->key($profileId), 1, 600);
    }

    public function crashIfArmed(int $profileId): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        if ($this->state->get($this->key($profileId)) === null) {
            return;
        }

        $this->state->forget($this->key($profileId));

        exit(1);
    }

    private function key(int $profileId): string
    {
        return "crash_after_write:{$profileId}";
    }
}
