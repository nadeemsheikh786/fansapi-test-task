<?php

namespace App\Refresh\Legacy;

use App\Models\Profile;
use App\Refresh\AttemptResult;
use App\Refresh\Outcome;
use App\Refresh\RefreshHandler;
use App\Upstream\UpstreamResponse;

/**
 * The handler as it ran during the incident. It is kept so the failure can be
 * reproduced on demand. Do not fix anything in this class.
 *
 * Three faults live here:
 *   1. It reads "likes" from the top level only, so the nested format gives 0.
 *   2. A missing value becomes 0 instead of staying unknown.
 *   3. It never looks at the HTTP status, so 429 and 500 are stored as a
 *      successful refresh with 0 likes.
 */
class LegacyRefreshHandler implements RefreshHandler
{
    public function handle(Profile $profile, UpstreamResponse $response, int $attemptNo = 1): AttemptResult
    {
        $json = json_decode($response->body, true);

        $likes = $json['likes'] ?? 0;

        $profile->forceFill([
            'likes_count' => $likes,
            'name' => $json['name'] ?? $profile->name,
            'about' => $json['about'] ?? $profile->about,
            'avatar_url' => $json['avatar_url'] ?? $profile->avatar_url,
            'upstream_revision' => $json['revision'] ?? $profile->upstream_revision,
            'last_attempt_at' => now(),
            'last_attempt_outcome' => 'success',
            'last_success_at' => now(),
            'consecutive_failures' => 0,
            'next_refresh_at' => now()->addHours(24),
            'refresh_pending_since' => null,
        ])->save();

        return new AttemptResult(
            outcome: Outcome::Success,
            httpStatus: $response->status,
            revision: $json['revision'] ?? null,
            likes: $likes,
        );
    }
}
