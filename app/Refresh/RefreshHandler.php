<?php

namespace App\Refresh;

use App\Models\Profile;
use App\Upstream\UpstreamResponse;

interface RefreshHandler
{
    /**
     * Turn one upstream response into a stored outcome. The handler decides
     * what reaches the profile row; the job decides what happens to the queue.
     */
    public function handle(Profile $profile, UpstreamResponse $response): AttemptResult;
}
