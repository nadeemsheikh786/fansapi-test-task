<?php

namespace App\Refresh;

enum Outcome: string
{
    case Success = 'success';
    case StaleIgnored = 'stale_ignored';
    case RateLimited = 'rate_limited';
    case TransientError = 'transient_error';
    case PermanentError = 'permanent_error';
    case Malformed = 'malformed';

    /** The upstream answered and the answer was usable. */
    public function isSuccess(): bool
    {
        return $this === self::Success || $this === self::StaleIgnored;
    }

    /** A later call can still succeed, so the job goes back on the queue. */
    public function shouldRetry(): bool
    {
        return $this === self::RateLimited || $this === self::TransientError;
    }

    public function logEvent(): string
    {
        return 'refresh.attempt.'.$this->value;
    }
}
