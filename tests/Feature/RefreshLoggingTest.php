<?php

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

const TEST_TOKEN = 'super-secret-upstream-token-9876';

function refreshLogContents(): string
{
    return collect(File::glob(storage_path('logs/refresh-*.log')))
        ->map(fn (string $path) => File::get($path))
        ->implode("\n");
}

beforeEach(function () {
    foreach (File::glob(storage_path('logs/refresh-*.log')) as $path) {
        File::delete($path);
    }

    useDatabaseQueue();
    config(['refresh.source' => 'http']);
});

afterEach(function () {
    foreach (File::glob(storage_path('logs/refresh-*.log')) as $path) {
        File::delete($path);
    }
});

it('writes one structured line per event and never writes the account token', function () {
    Http::fake(fn () => Http::response('', 500));

    $account = Account::factory()->create(['api_token' => TEST_TOKEN]);
    $profile = Profile::factory()->create([
        'account_id' => $account->id,
        'username' => 'madison420ivy',
        'refresh_pending_since' => now(),
    ]);

    RefreshProfileJob::dispatch($profile->id);
    workRefreshQueue();

    $log = refreshLogContents();

    expect($log)->toContain('"profile_id":'.$profile->id)
        ->and($log)->toContain('"account_id":'.$account->id)
        ->and($log)->toContain('"username":"madison420ivy"')
        ->and($log)->toContain('"event":"refresh.attempt.started"')
        ->and($log)->toContain('"event":"refresh.attempt.transient_error"')
        ->and($log)->toContain('"error_code":"upstream_500_empty"')
        ->and($log)->not->toContain(TEST_TOKEN);

    $firstLine = json_decode(strtok($log, "\n"), true);

    expect($firstLine)->toHaveKeys(['message', 'context'])
        ->and($firstLine['context'])->toHaveKeys(['job_uuid', 'profile_id', 'account_id', 'worker_pid']);
});

it('records the job uuid so every line of one attempt can be found', function () {
    Http::fake(fn () => Http::response(upstreamFixture('nested_ok.json'), 200));

    $profile = Profile::factory()->create(['refresh_pending_since' => now()]);

    RefreshProfileJob::dispatch($profile->id);
    workRefreshQueue();

    $uuids = collect(explode("\n", trim(refreshLogContents())))
        ->filter()
        ->map(fn (string $line) => json_decode($line, true)['context']['job_uuid'] ?? null)
        ->filter()
        ->unique();

    expect($uuids)->toHaveCount(1);
});
