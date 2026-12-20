<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    private const COLUMNS = [
        'id', 'username', 'name', 'likes_count', 'upstream_revision',
        'last_attempt_at', 'last_attempt_outcome', 'last_success_at',
        'last_failure_at', 'last_failure_code', 'consecutive_failures',
        'next_refresh_at', 'refresh_pending_since',
    ];

    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('q', ''));

        $profiles = $search === ''
            ? Profile::query()->orderBy('id')->paginate(20)
            : Profile::search($search)->paginate(20);

        return response()->json([
            'data' => $profiles->through(fn (Profile $profile) => $profile->only(self::COLUMNS))->items(),
            'total' => $profiles->total(),
            'per_page' => $profiles->perPage(),
            'current_page' => $profiles->currentPage(),
        ]);
    }

    public function show(Profile $profile): JsonResponse
    {
        return response()->json(['data' => $profile->only(self::COLUMNS)]);
    }
}
