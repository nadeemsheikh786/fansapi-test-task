<?php

namespace App\Refresh;

use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Upstream\UpstreamResponse;
use Carbon\CarbonInterface;

/**
 * One row per upstream call, not per job. The job uses the row count to know
 * how many real calls it has already made, so releases that never reached the
 * upstream do not use up the attempt budget.
 */
class RefreshAttemptRecorder
{
    public function record(
        Profile $profile,
        string $jobUuid,
        int $attemptNo,
        AttemptResult $result,
        UpstreamResponse $response,
        CarbonInterface $startedAt,
    ): RefreshAttempt {
        return RefreshAttempt::create([
            'profile_id' => $profile->id,
            'account_id' => $profile->account_id,
            'job_uuid' => $jobUuid,
            'attempt_no' => $attemptNo,
            'outcome' => $result->outcome->value,
            'http_status' => $result->httpStatus,
            'error_code' => $result->errorCode,
            'response_format' => $result->format,
            'revision' => $result->revision,
            'likes' => $result->likes,
            'retry_delay_s' => $result->retryDelaySeconds,
            'cooldown_until' => $result->cooldownUntil,
            'duration_ms' => $response->durationMs,
            'peak_memory_kb' => (int) (memory_get_peak_usage(true) / 1024),
            'worker_pid' => getmypid() ?: 0,
            'started_at' => $startedAt,
            'finished_at' => now(),
        ]);
    }

    public function countFor(string $jobUuid): int
    {
        return RefreshAttempt::where('job_uuid', $jobUuid)->count();
    }
}
