<?php

namespace App\Jobs;

use App\Jobs\Middleware\AccountGate;
use App\Jobs\Middleware\LogContext;
use App\Logging\RefreshLogger;
use App\Models\Profile;
use App\Refresh\AccountCooldown;
use App\Refresh\Outcome;
use App\Refresh\RefreshAttemptRecorder;
use App\Refresh\RefreshFailed;
use App\Refresh\RefreshHandler;
use App\Refresh\ProfileWriter;
use App\Support\CrashSwitch;
use App\Upstream\ProfileSource;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Str;
use Throwable;

/**
 * Refresh one profile. The job carries only the profile id, so a large model
 * is never serialised into the queue payload.
 *
 * The job counts its own upstream calls from the attempt rows. A release that
 * never reached the upstream, for example a cooldown release, does not use up
 * the budget.
 */
class RefreshProfileJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public bool $failOnTimeout = true;

    public int $timeout;

    public int $uniqueFor;

    public ?int $accountId = null;

    public ?string $username = null;

    public function __construct(public int $profileId)
    {
        $this->timeout = config('refresh.job.timeout');
        // Longer than the retry window, so a job can never be queued twice
        // while an earlier copy is still retrying.
        $this->uniqueFor = config('refresh.job.retry_until_minutes') * 60 * 2;

        $this->onQueue(config('refresh.job.queue'));
    }

    public function uniqueId(): string
    {
        return (string) $this->profileId;
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(config('refresh.job.retry_until_minutes'));
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [
            new LogContext(app(RefreshLogger::class)),
            app(AccountGate::class),
            (new WithoutOverlapping("profile:{$this->profileId}"))
                ->releaseAfter(10)
                ->expireAfter(config('refresh.job.overlap_expire_seconds')),
        ];
    }

    public function handle(
        ProfileSource $source,
        RefreshHandler $handler,
        RefreshAttemptRecorder $recorder,
        AccountCooldown $cooldown,
        RefreshLogger $log,
    ): void {
        $profile = Profile::query()->with('account')->find($this->profileId);

        if ($profile === null) {
            return;
        }

        $jobUuid = $this->job?->uuid() ?? (string) Str::uuid();
        $attemptNo = $recorder->countFor($jobUuid) + 1;
        $maxAttempts = config('refresh.job.max_upstream_attempts');

        $cooldown->reportRecovery($profile->account_id);

        $log->event('refresh.attempt.started', ['attempt_no' => $attemptNo]);

        $startedAt = now();
        $response = $source->fetch($profile);
        $result = $handler->handle($profile, $response, $attemptNo);

        $recorder->record($profile, $jobUuid, $attemptNo, $result, $response, $startedAt);

        // Does nothing unless workload:crash-replay armed this profile.
        app(CrashSwitch::class)->crashIfArmed($profile->id);

        $log->event($result->outcome->logEvent(), [
            'attempt_no' => $attemptNo,
            'http_status' => $result->httpStatus,
            'error_code' => $result->errorCode,
            'response_format' => $result->format,
            'revision' => $result->revision,
            'likes' => $result->likes,
            'duration_ms' => $response->durationMs,
            'delay_s' => $result->retryDelaySeconds,
        ], $result->outcome->isSuccess() ? 'info' : 'warning');

        if ($result->outcome === Outcome::RateLimited) {
            $cooldown->start($profile->account_id, (int) $result->retryDelaySeconds);
        }

        if (! $result->outcome->shouldRetry()) {
            if (! $result->outcome->isSuccess()) {
                $this->fail(new RefreshFailed(
                    (string) $result->errorCode,
                    (string) $result->errorMessage,
                ));
            }

            return;
        }

        if ($attemptNo >= $maxAttempts) {
            $this->fail(new RefreshFailed(
                (string) $result->errorCode,
                'The upstream did not answer after '.$maxAttempts.' calls.',
            ));

            return;
        }

        $this->release((int) $result->retryDelaySeconds);
    }

    /**
     * Last stop. The profile must never stay marked as pending after the job
     * gives up, or the scheduler will not pick it again until the stale rule
     * releases it.
     */
    public function failed(?Throwable $exception): void
    {
        $profile = Profile::query()->find($this->profileId);

        if ($profile === null || $profile->refresh_pending_since === null) {
            return;
        }

        app(ProfileWriter::class)->recordFailure(
            $profile,
            $profile->last_attempt_outcome === Outcome::RateLimited->value
                ? Outcome::RateLimited
                : Outcome::TransientError,
            $exception instanceof RefreshFailed ? $exception->errorCode : ($profile->last_failure_code ?? 'job_failed'),
            $exception?->getMessage() ?? 'The job failed.',
            final: true,
        );

        app(RefreshLogger::class)->event('refresh.failed', [
            'profile_id' => $this->profileId,
            'account_id' => $this->accountId,
            'error_code' => $exception instanceof RefreshFailed ? $exception->errorCode : null,
        ], 'error');
    }
}

