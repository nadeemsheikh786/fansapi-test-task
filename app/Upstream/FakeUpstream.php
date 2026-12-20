<?php

namespace App\Upstream;

use App\Support\StateStore;

/**
 * The local stand-in for the real upstream. One engine serves both the
 * in-process source and the HTTP controller, so both answer the same way.
 *
 * Scenario per account, in the state store:
 *   format              ok_legacy | ok_nested | ok_mixed
 *   rate_limited_until  unix timestamp, 429 without Retry-After until then
 *   error_rate          share of HTTP 500 with an empty body, 0.0 to 1.0
 *   slow_ms             delay before the answer
 */
class FakeUpstream
{
    public function __construct(private readonly StateStore $state) {}

    /** @param array<string, mixed> $scenario */
    public function setScenario(int $accountId, array $scenario): void
    {
        $this->state->put("fake_upstream:account:{$accountId}:scenario", $scenario + $this->defaults());
    }

    /** @return array<string, mixed> */
    public function scenario(int $accountId): array
    {
        $scenario = $this->state->get("fake_upstream:account:{$accountId}:scenario");

        return is_array($scenario) ? $scenario + $this->defaults() : $this->defaults();
    }

    public function setSeed(int $seed): void
    {
        $this->state->put('fake_upstream:seed', $seed);
    }

    /**
     * Give a profile its starting point, so the fake can serve increasing
     * revisions from the value the database already holds.
     */
    public function seedProfile(string $username, int $likes, int $revision): void
    {
        $this->state->put("fake_upstream:profile:{$username}:likes_base", $likes);
        $this->state->put("fake_upstream:profile:{$username}:revision_base", $revision);
        $this->state->put("fake_upstream:profile:{$username}:revision", $revision);
        $this->state->put("fake_upstream:profile:{$username}:calls", 0);
    }

    public function respond(string $username, int $accountId): UpstreamResponse
    {
        $scenario = $this->scenario($accountId);
        $startedAt = hrtime(true);

        if ($scenario['slow_ms'] > 0) {
            usleep($scenario['slow_ms'] * 1000);
        }

        $call = $this->state->increment("fake_upstream:profile:{$username}:calls");
        $roll = $this->roll($username, $call);

        if ($scenario['rate_limited_until'] > time()) {
            return UpstreamResponse::http(429, '', [], $this->elapsedMs($startedAt));
        }

        if ($roll < (float) $scenario['error_rate']) {
            return UpstreamResponse::http(500, '', [], $this->elapsedMs($startedAt));
        }

        $format = $scenario['format'] === 'ok_mixed'
            ? ($roll < 0.5 ? 'ok_legacy' : 'ok_nested')
            : $scenario['format'];

        $revisionBase = (int) $this->state->get("fake_upstream:profile:{$username}:revision_base", 0);

        // static_revision serves the same answer every time, which is what a
        // replay of one job sees.
        $revision = $scenario['static_revision']
            ? $revisionBase + 1
            : $this->state->increment("fake_upstream:profile:{$username}:revision");

        $likesBase = (int) $this->state->get("fake_upstream:profile:{$username}:likes_base", 100_000);
        $likes = $likesBase + 1000 * max(0, $revision - $revisionBase);

        return UpstreamResponse::http(
            200,
            $this->body($username, $likes, $revision, $format),
            ['Content-Type' => 'application/json'],
            $this->elapsedMs($startedAt),
        );
    }

    private function body(string $username, int $likes, int $revision, string $format): string
    {
        $fields = [
            'username' => $username,
            'name' => 'Example Creator',
            'about' => 'Placeholder biography text for local runs.',
            'avatar_url' => 'https://cdn.example.test/avatars/'.$username.'.jpg',
            'likes' => $likes,
            'posts' => 800 + $revision,
            'photos' => 640 + $revision,
            'videos' => 170 + $revision,
            'subscribers' => 9400 + $revision,
        ];

        $payload = $format === 'ok_legacy'
            ? $fields + ['revision' => $revision]
            : ['profile' => $fields, 'revision' => $revision];

        return json_encode($payload, JSON_THROW_ON_ERROR);
    }

    /** A repeatable number in [0, 1) for one call of one profile. */
    private function roll(string $username, int $call): float
    {
        $seed = (int) $this->state->get('fake_upstream:seed', 42);

        return (crc32("{$seed}:{$username}:{$call}") % 10_000) / 10_000;
    }

    private function elapsedMs(int $startedAt): int
    {
        return (int) ((hrtime(true) - $startedAt) / 1_000_000);
    }

    /** @return array<string, mixed> */
    private function defaults(): array
    {
        return [
            'format' => 'ok_nested',
            'rate_limited_until' => 0,
            'error_rate' => 0.0,
            'slow_ms' => 0,
            'static_revision' => false,
        ];
    }
}
