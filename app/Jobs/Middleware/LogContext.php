<?php

namespace App\Jobs\Middleware;

use App\Logging\RefreshLogger;
use App\Models\Profile;
use Closure;

/**
 * Fill the shared log context once per attempt. Every later line of the same
 * attempt then carries the same job_uuid, profile_id and account_id.
 */
class LogContext
{
    public function __construct(private readonly RefreshLogger $log) {}

    public function handle(object $job, Closure $next): void
    {
        $profile = Profile::query()->find($job->profileId, ['id', 'account_id', 'username']);

        if ($profile === null) {
            return;
        }

        $job->accountId = $profile->account_id;
        $job->username = $profile->username;

        $this->log->withContext([
            'account_id' => $profile->account_id,
            'profile_id' => $profile->id,
            'username' => $profile->username,
            'job_uuid' => $job->job?->uuid(),
            'attempt_no' => $job->attempts(),
            'worker_pid' => getmypid() ?: 0,
        ]);

        try {
            $next($job);
        } finally {
            $this->log->clearContext();
        }
    }
}
