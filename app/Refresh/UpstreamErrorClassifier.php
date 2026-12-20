<?php

namespace App\Refresh;

use App\Upstream\UpstreamResponse;

/**
 * Decide what one upstream response means. Only this class maps a status to an
 * outcome, so the retry rules live in one place.
 *
 * A malformed body is never retried. A format change is not temporary, and
 * retries only add load to an upstream that already has trouble.
 */
class UpstreamErrorClassifier
{
    public function classify(UpstreamResponse $response): Classification
    {
        if ($response->failedToConnect()) {
            return new Classification(Outcome::TransientError, $response->transportError);
        }

        $status = (int) $response->status;

        if ($status === 200) {
            return $response->bodyTruncated
                ? new Classification(Outcome::Malformed, 'body_too_large')
                : new Classification(Outcome::Success);
        }

        if ($status === 429) {
            return new Classification(
                Outcome::RateLimited,
                'upstream_429',
                $this->retryAfter($response->header('Retry-After')),
            );
        }

        if (in_array($status, [500, 502, 503, 504], true)) {
            $code = 'upstream_'.$status.(trim($response->body) === '' ? '_empty' : '');

            return new Classification(Outcome::TransientError, $code);
        }

        if (in_array($status, [401, 403], true)) {
            return new Classification(Outcome::PermanentError, 'auth');
        }

        if (in_array($status, [404, 410], true)) {
            return new Classification(Outcome::PermanentError, 'not_found');
        }

        if ($status >= 400 && $status < 500) {
            return new Classification(Outcome::PermanentError, 'upstream_'.$status);
        }

        return new Classification(Outcome::PermanentError, 'unexpected_status_'.$status);
    }

    /** Retry-After carries either a number of seconds or an HTTP date. */
    private function retryAfter(?string $header): ?int
    {
        if ($header === null || trim($header) === '') {
            return null;
        }

        $header = trim($header);

        if (ctype_digit($header)) {
            return (int) $header;
        }

        $timestamp = strtotime($header);

        if ($timestamp === false) {
            return null;
        }

        return max(0, $timestamp - time());
    }
}
