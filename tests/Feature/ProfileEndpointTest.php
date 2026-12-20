<?php

use App\Models\Profile;

it('lists profiles without exposing account credentials', function () {
    Profile::factory()->fetched(likes: 121_000, revision: 11)->create(['username' => 'madison420ivy']);

    $response = $this->getJson('/profiles');

    $response->assertOk()
        ->assertJsonPath('data.0.username', 'madison420ivy')
        ->assertJsonPath('data.0.likes_count', 121_000);

    expect($response->content())->not->toContain('api_token');
});

it('finds a profile by search text', function () {
    Profile::factory()->create(['username' => 'madison420ivy', 'name' => 'Example Creator']);
    Profile::factory()->create(['username' => 'someone_else', 'name' => 'Another Person']);

    $this->getJson('/profiles?q=madison')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.username', 'madison420ivy');
});

it('shows one profile with its attempt fields', function () {
    $profile = Profile::factory()->fetched(likes: 121_000, revision: 11)->create();

    $this->getJson('/profiles/'.$profile->id)
        ->assertOk()
        ->assertJsonPath('data.likes_count', 121_000)
        ->assertJsonPath('data.upstream_revision', 11)
        ->assertJsonPath('data.last_attempt_outcome', 'success');
});
