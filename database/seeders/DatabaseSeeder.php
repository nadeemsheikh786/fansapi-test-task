<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Profile;
use App\Upstream\FakeUpstream;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * A small starting point so the application can be run by hand right after
 * setup. The repeatable workload seeds its own data and does not use this.
 */
class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $upstream = app(FakeUpstream::class);

        $noisy = Account::create([
            'name' => 'Noisy',
            'api_token' => 'local-noisy-token',
            'max_concurrency' => 2,
        ]);

        $healthy = Account::create([
            'name' => 'Healthy',
            'api_token' => 'local-healthy-token',
            'max_concurrency' => 2,
        ]);

        $upstream->setScenario($noisy->id, [
            'format' => 'ok_nested',
            'rate_limited_until' => time() + 20,
            'error_rate' => 0.1,
        ]);

        $upstream->setScenario($healthy->id, ['format' => 'ok_mixed']);

        // The profile from the task, at the state it had before the incident.
        $this->profile($healthy, 'madison420ivy', 120_000, 10, $upstream);

        foreach (range(1, 9) as $index) {
            $this->profile($noisy, "noisy_creator_{$index}", 100_000 + $index * 10, 5, $upstream);
        }

        foreach (range(1, 4) as $index) {
            $this->profile($healthy, "healthy_creator_{$index}", 100_000 + $index * 10, 5, $upstream);
        }
    }

    private function profile(
        Account $account,
        string $username,
        int $likes,
        int $revision,
        FakeUpstream $upstream,
    ): void {
        Profile::create([
            'account_id' => $account->id,
            'username' => $username,
            'name' => 'Example Creator',
            'about' => 'Placeholder biography text for local runs.',
            'likes_count' => $likes,
            'upstream_revision' => $revision,
            'last_attempt_at' => now()->subDay(),
            'last_attempt_outcome' => 'success',
            'last_success_at' => now()->subDay(),
            'next_refresh_at' => now()->subMinute(),
        ]);

        $upstream->seedProfile($username, $likes, $revision);
    }
}
