<?php

namespace App\Refresh;

use App\Logging\RefreshLogger;
use App\Models\Profile;
use App\Upstream\UpstreamResponse;

/**
 * The handler that replaced the broken one.
 *
 * Order matters: classify the transport first, then parse, then write. A
 * response only reaches the data columns after both checks pass, so a 429, a
 * 500 or an unreadable body can never be stored as a refreshed profile.
 */
class ValidatingRefreshHandler implements RefreshHandler
{
    public function __construct(
        private readonly UpstreamErrorClassifier $classifier,
        private readonly ProfilePayloadParser $parser,
        private readonly ProfileWriter $writer,
        private readonly Backoff $backoff,
        private readonly RefreshLogger $log,
    ) {}

    public function handle(Profile $profile, UpstreamResponse $response, int $attemptNo = 1): AttemptResult
    {
        $classification = $this->classifier->classify($response);

        return match (true) {
            $classification->outcome === Outcome::Success => $this->store($profile, $response, $attemptNo),
            $classification->outcome === Outcome::RateLimited => $this->rateLimited($profile, $response, $classification, $attemptNo),
            $classification->outcome === Outcome::TransientError => $this->transient($profile, $response, $classification, $attemptNo),
            default => $this->permanent($profile, $response, $classification),
        };
    }

    private function store(Profile $profile, UpstreamResponse $response, int $attemptNo): AttemptResult
    {
        try {
            $parsed = $this->parser->parse($response->body);
        } catch (MalformedPayload $e) {
            return $this->malformed($profile, $response, $e);
        }

        if ($parsed->warnings !== []) {
            $this->log->event('refresh.payload.fields_dropped', [
                'profile_id' => $profile->id,
                'fields' => $parsed->warnings,
                'response_format' => $parsed->format,
            ], 'warning');
        }

        if (! $this->writer->applySuccess($profile, $parsed)) {
            $this->writer->recordStaleIgnored($profile);

            return new AttemptResult(
                outcome: Outcome::StaleIgnored,
                httpStatus: $response->status,
                format: $parsed->format,
                revision: $parsed->revision,
                likes: $parsed->likes,
            );
        }

        return new AttemptResult(
            outcome: Outcome::Success,
            httpStatus: $response->status,
            format: $parsed->format,
            revision: $parsed->revision,
            likes: $parsed->likes,
        );
    }

    private function malformed(Profile $profile, UpstreamResponse $response, MalformedPayload $e): AttemptResult
    {
        $this->writer->recordFailure($profile, Outcome::Malformed, $e->errorCode, $e->getMessage(), final: true);

        $this->log->event('refresh.attempt.malformed', [
            'profile_id' => $profile->id,
            'http_status' => $response->status,
            'error_code' => $e->errorCode,
            'body_bytes' => strlen($response->body),
        ], 'error');

        return new AttemptResult(
            outcome: Outcome::Malformed,
            httpStatus: $response->status,
            errorCode: $e->errorCode,
            errorMessage: $e->getMessage(),
        );
    }

    private function rateLimited(
        Profile $profile,
        UpstreamResponse $response,
        Classification $classification,
        int $attemptNo,
    ): AttemptResult {
        $max = config('refresh.rate_limit.max_cooldown_s');

        // Without Retry-After there is no hint, so a jittered wait decides.
        // A fixed wait makes every job of the account return in the same
        // second and the upstream is hit by the same burst again.
        $ceiling = config('refresh.rate_limit.default_cooldown_s') * (2 ** max(0, $attemptNo - 1));

        $delay = $classification->retryAfterSeconds !== null
            ? min($classification->retryAfterSeconds, $max)
            : $this->backoff->jitter((int) min($ceiling, $max));

        $message = 'The upstream refused the call with HTTP 429.';

        $this->writer->recordFailure($profile, Outcome::RateLimited, $classification->errorCode, $message, final: false);

        return new AttemptResult(
            outcome: Outcome::RateLimited,
            httpStatus: $response->status,
            errorCode: $classification->errorCode,
            errorMessage: $message,
            retryDelaySeconds: (int) min($delay, $max),
        );
    }

    private function transient(
        Profile $profile,
        UpstreamResponse $response,
        Classification $classification,
        int $attemptNo,
    ): AttemptResult {
        $message = $response->failedToConnect()
            ? 'The upstream call did not complete: '.$response->transportError
            : 'The upstream answered with HTTP '.$response->status.'.';

        $this->writer->recordFailure($profile, Outcome::TransientError, $classification->errorCode, $message, final: false);

        return new AttemptResult(
            outcome: Outcome::TransientError,
            httpStatus: $response->status,
            errorCode: $classification->errorCode,
            errorMessage: $message,
            retryDelaySeconds: $this->backoff->delay($attemptNo),
        );
    }

    private function permanent(Profile $profile, UpstreamResponse $response, Classification $classification): AttemptResult
    {
        $message = 'The upstream answered with HTTP '.$response->status.' and will not be retried.';

        $this->writer->recordFailure($profile, Outcome::PermanentError, $classification->errorCode, $message, final: true);

        $this->log->event('refresh.attempt.permanent_error', [
            'profile_id' => $profile->id,
            'http_status' => $response->status,
            'error_code' => $classification->errorCode,
        ], $classification->errorCode === 'auth' ? 'error' : 'warning');

        return new AttemptResult(
            outcome: Outcome::PermanentError,
            httpStatus: $response->status,
            errorCode: $classification->errorCode,
            errorMessage: $message,
        );
    }
}

