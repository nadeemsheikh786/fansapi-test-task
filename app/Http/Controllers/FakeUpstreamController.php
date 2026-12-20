<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use App\Upstream\FakeUpstream;
use Illuminate\Http\Response;

class FakeUpstreamController extends Controller
{
    public function __construct(private readonly FakeUpstream $upstream) {}

    public function show(string $username): Response
    {
        $profile = Profile::query()
            ->where('username', $username)
            ->first(['id', 'username', 'account_id']);

        if ($profile === null) {
            return response('', 404);
        }

        $answer = $this->upstream->respond($profile->username, $profile->account_id);

        return response($answer->body, (int) $answer->status, $answer->headers);
    }
}
