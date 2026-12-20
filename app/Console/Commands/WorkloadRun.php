<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Profile;
use App\Upstream\FakeUpstream;
use Illuminate\Console\Command;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A repeatable local workload, so the before state and the after state can be
 * compared with numbers instead of opinions.
 *
 * Two accounts: one noisy account that the fake upstream rate limits for the
 * first seconds and then answers with some 500s, and one healthy account. The
 * same seed gives the same sequence of answers in both runs.
 *
 * The workers run inside this process. They are the real queue, the real job
 * and the real worker class, but the parallel work of several worker hosts is
 * only simulated by taking several jobs per loop. The README says what that
 * does and does not show.
 */
class WorkloadRun extends Command
{
    protected $signature = 'workload:run
        {--handler=fixed : legacy or fixed}
        {--seed=42 : repeat the same upstream answers}
        {--duration=90 : seconds to run}
        {--workers=4 : jobs taken per loop}
        {--noisy-profiles=60}
        {--healthy-profiles=20}
        {--rate-limit-seconds=20}
        {--error-rate=0.1}';

    protected $description = 'Run the repeatable local workload and record samples';

    private const SAMPLE_EVERY_MS = 2000;

    public function handle(FakeUpstream $upstream): int
    {
        $handler = (string) $this->option('handler');
        $label = $handler === 'legacy' ? 'legacy' : 'fixed';

        config([
            'refresh.handler' => $label,
            'refresh.source' => 'fake',
            // The old pipeline had no per-account limits at all.
            'refresh.isolation_enabled' => $label === 'fixed',
            'queue.default' => 'database',
        ]);

        $this->components->info("Workload run: {$label} handler, seed ".$this->option('seed'));

        [$noisy, $healthy] = $this->seedData($upstream);

        $worker = app('queue.worker');
        $options = $this->workerOptions();

        $startedAt = hrtime(true);
        $duration = (int) $this->option('duration') * 1000;
        $workers = (int) $this->option('workers');
        $lastDispatch = -1000;
        $lastSample = -self::SAMPLE_EVERY_MS;

        $bar = $this->output->createProgressBar((int) $this->option('duration'));
        $bar->start();

        while (($elapsed = $this->elapsedMs($startedAt)) < $duration) {
            if ($elapsed - $lastDispatch >= 1000) {
                Artisan::call('profiles:dispatch-due');
                $lastDispatch = $elapsed;
                $bar->setProgress((int) ($elapsed / 1000));
            }

            for ($slot = 0; $slot < $workers; $slot++) {
                $worker->runNextJob('database', config('refresh.job.queue'), $options);
            }

            if ($elapsed - $lastSample >= self::SAMPLE_EVERY_MS) {
                $this->sample($label, $elapsed, [$noisy, $healthy]);
                $lastSample = $elapsed;
            }

            if ($this->nothingLeftToDo()) {
                break;
            }
        }

        $bar->finish();
        $this->newLine(2);

        $this->sample($label, $this->elapsedMs($startedAt), [$noisy, $healthy]);

        $this->components->info('Finished after '.round($this->elapsedMs($startedAt) / 1000, 1).' s.');
        $this->components->info("Now run: php artisan workload:report --handler={$label}");

        return self::SUCCESS;
    }

    /** @return array{0: Account, 1: Account} */
    private function seedData(FakeUpstream $upstream): array
    {
        $this->truncate();
        Cache::store(config('refresh.state_store'))->clear();
        Cache::clear();
        DB::table('cache_locks')->delete();

        $upstream->setSeed((int) $this->option('seed'));

        $noisy = Account::create(['name' => 'Noisy', 'api_token' => 'local-noisy-token', 'max_concurrency' => 2]);
        $healthy = Account::create(['name' => 'Healthy', 'api_token' => 'local-healthy-token', 'max_concurrency' => 2]);

        $upstream->setScenario($noisy->id, [
            'format' => 'ok_nested',
            'rate_limited_until' => time() + (int) $this->option('rate-limit-seconds'),
            'error_rate' => (float) $this->option('error-rate'),
        ]);

        $upstream->setScenario($healthy->id, ['format' => 'ok_mixed']);

        $this->createProfiles($noisy, (int) $this->option('noisy-profiles'), 'noisy', $upstream);
        $this->createProfiles($healthy, (int) $this->option('healthy-profiles'), 'healthy', $upstream);

        // The profile from the task, at the state it had before the incident.
        $example = Profile::create([
            'account_id' => $healthy->id,
            'username' => 'madison420ivy',
            'name' => 'Example Creator',
            'likes_count' => 120_000,
            'upstream_revision' => 10,
            'last_attempt_at' => now()->subDay(),
            'last_attempt_outcome' => 'success',
            'last_success_at' => now()->subDay(),
            'next_refresh_at' => now()->subMinute(),
        ]);

        $upstream->seedProfile($example->username, 120_000, 10);

        return [$noisy, $healthy];
    }

    private function createProfiles(Account $account, int $count, string $prefix, FakeUpstream $upstream): void
    {
        foreach (range(1, $count) as $index) {
            $username = "{$prefix}_creator_{$index}";

            Profile::create([
                'account_id' => $account->id,
                'username' => $username,
                'name' => 'Example Creator '.$index,
                'likes_count' => 100_000 + $index * 10,
                'upstream_revision' => 5,
                'last_attempt_at' => now()->subDay(),
                'last_attempt_outcome' => 'success',
                'last_success_at' => now()->subDay(),
                'next_refresh_at' => now()->subMinute(),
            ]);

            $upstream->seedProfile($username, 100_000 + $index * 10, 5);
        }
    }

    private function workerOptions(): WorkerOptions
    {
        return new WorkerOptions(
            name: 'workload',
            sleep: 0,
            maxTries: 0,
            timeout: config('refresh.job.timeout'),
        );
    }

    private function sample(string $label, int $elapsedMs, array $accounts): void
    {
        $now = now();

        $ready = DB::table('jobs')->where('available_at', '<=', $now->getTimestamp())->count();
        $delayed = DB::table('jobs')->where('available_at', '>', $now->getTimestamp())->count();

        foreach ($accounts as $account) {
            $oldestPending = DB::table('profiles')
                ->where('account_id', $account->id)
                ->whereNotNull('refresh_pending_since')
                ->min('refresh_pending_since');

            DB::table('workload_samples')->insert([
                'run_label' => $label,
                'elapsed_ms' => $elapsedMs,
                'queue_ready' => $ready,
                'queue_delayed' => $delayed,
                'account_id' => $account->id,
                'oldest_pending_age_s' => $oldestPending === null
                    ? null
                    : max(0, $now->getTimestamp() - strtotime($oldestPending)),
                'successes' => DB::table('refresh_attempts')
                    ->where('account_id', $account->id)
                    ->where('outcome', 'success')
                    ->count(),
                'upstream_calls' => DB::table('refresh_attempts')
                    ->where('account_id', $account->id)
                    ->count(),
                'sampled_at' => $now,
            ]);
        }
    }

    private function nothingLeftToDo(): bool
    {
        return DB::table('jobs')->count() === 0
            && Profile::query()->where('next_refresh_at', '<=', now())->doesntExist();
    }

    private function truncate(): void
    {
        Schema::withoutForeignKeyConstraints(function () {
            foreach (['workload_samples', 'refresh_attempts', 'profiles', 'accounts', 'jobs', 'failed_jobs'] as $table) {
                DB::table($table)->delete();
            }
        });
    }

    private function elapsedMs(int $startedAt): int
    {
        return (int) ((hrtime(true) - $startedAt) / 1_000_000);
    }
}
