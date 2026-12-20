<?php

namespace App\Refresh;

use App\Models\Profile;
use Illuminate\Support\Facades\DB;

/**
 * The only place that changes profile data.
 *
 * A successful write is one conditional UPDATE guarded by the stored revision.
 * If a newer revision is already stored, zero rows change and the response is
 * recorded as stale instead of overwriting fresh data. The guard uses "<=", so
 * running the same response twice writes the same values again, which is a
 * no-op success rather than a false stale.
 */
class ProfileWriter
{
    public function __construct(private readonly RefreshPolicy $policy) {}

    /** @return bool true when this response became the stored state */
    public function applySuccess(Profile $profile, ParsedProfile $parsed): bool
    {
        $now = now();

        return DB::transaction(function () use ($profile, $parsed, $now) {
            $affected = DB::table('profiles')
                ->where('id', $profile->id)
                ->where(fn ($query) => $query
                    ->whereNull('upstream_revision')
                    ->orWhere('upstream_revision', '<=', $parsed->revision))
                ->update(array_merge($parsed->fields, [
                    'likes_count' => $parsed->likes,
                    'upstream_revision' => $parsed->revision,
                    'last_attempt_at' => $now,
                    'last_attempt_outcome' => Outcome::Success->value,
                    'last_success_at' => $now,
                    'consecutive_failures' => 0,
                    'next_refresh_at' => $now->copy()->add($this->policy->intervalFor($parsed->likes)),
                    'refresh_pending_since' => null,
                    'updated_at' => $now,
                ]));

            return $affected === 1;
        });
    }

    /** The upstream answered with data older than what is stored. */
    public function recordStaleIgnored(Profile $profile): void
    {
        DB::table('profiles')->where('id', $profile->id)->update([
            'last_attempt_at' => now(),
            'last_attempt_outcome' => Outcome::StaleIgnored->value,
            'refresh_pending_since' => null,
            'updated_at' => now(),
        ]);
    }

    /**
     * Record a failed attempt. Data columns are never touched here, so a bad
     * response can never reduce or erase a stored count.
     *
     * consecutive_failures counts refresh cycles, not attempts, so it grows by
     * one when the job gives up and not once per upstream call.
     */
    public function recordFailure(
        Profile $profile,
        Outcome $outcome,
        ?string $code,
        ?string $message,
        bool $final,
    ): void {
        $now = now();

        $values = [
            'last_attempt_at' => $now,
            'last_attempt_outcome' => $outcome->value,
            'last_failure_at' => $now,
            'last_failure_code' => $code,
            'last_failure_message' => $message === null ? null : mb_substr($message, 0, 500),
            'updated_at' => $now,
        ];

        if ($final) {
            $failures = $profile->consecutive_failures + 1;

            $values['consecutive_failures'] = $failures;
            $values['refresh_pending_since'] = null;
            $values['next_refresh_at'] = $code === 'not_found'
                ? $now->copy()->addHours(config('refresh.interval.cold_hours'))
                : $now->copy()->add($this->policy->failureInterval($failures));
        }

        DB::table('profiles')->where('id', $profile->id)->update($values);
    }
}
