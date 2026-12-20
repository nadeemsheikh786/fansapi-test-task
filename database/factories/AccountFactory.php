<?php

namespace Database\Factories;

use App\Models\Account;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Account> */
class AccountFactory extends Factory
{
    protected $model = Account::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->unique()->company(),
            'api_token' => 'local-test-token-'.$this->faker->unique()->numerify('######'),
            'max_concurrency' => 2,
        ];
    }
}
