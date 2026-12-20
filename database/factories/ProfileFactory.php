<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Profile> */
class ProfileFactory extends Factory
{
    protected $model = Profile::class;

    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'username' => $this->faker->unique()->userName(),
            'name' => $this->faker->name(),
            'about' => $this->faker->sentence(),
            'avatar_url' => 'https://cdn.example.test/avatars/'.$this->faker->uuid().'.jpg',
            'likes_count' => null,
            'upstream_revision' => null,
            'next_refresh_at' => now(),
        ];
    }

    public function fetched(int $likes, int $revision): static
    {
        return $this->state(fn () => [
            'likes_count' => $likes,
            'upstream_revision' => $revision,
            'last_attempt_at' => now()->subHours(2),
            'last_attempt_outcome' => 'success',
            'last_success_at' => now()->subHours(2),
        ]);
    }
}
