<?php

namespace App\Upstream;

use App\Models\Profile;

class FakeUpstreamSource implements ProfileSource
{
    public function __construct(private readonly FakeUpstream $upstream) {}

    public function fetch(Profile $profile): UpstreamResponse
    {
        return $this->upstream->respond($profile->username, $profile->account_id);
    }
}
