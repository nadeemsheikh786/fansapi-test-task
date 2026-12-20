<?php

namespace App\Upstream;

use App\Models\Profile;

interface ProfileSource
{
    /**
     * Perform one upstream call. The implementation never throws for an
     * upstream failure; it returns the response and lets the classifier decide.
     */
    public function fetch(Profile $profile): UpstreamResponse;
}
