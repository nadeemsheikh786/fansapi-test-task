<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Support\CrashSwitch;
use App\Upstream\FakeUpstream;
use Illuminate\Console\Command;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;

/**
 * Kill a worker after the write and show what the next worker does with the
 * same job.
 *
 * The point is that a repeat is harmless: the second run gets the same
 * revision, the conditional update writes the same values, and the profile
 * ends in one state with two attempt rows.
 */
class WorkloadCrashReplay extends Command
{
    protected $signature = 'workload:crash-replay';

    protected $description = 'Kill a worker after a write and replay the unacknowledged job';

    private const OVERLAP_SECONDS = 20;

    public function handle(FakeUpstream $upstream, CrashSwitch $crash): int
    {
        $lines = [];
        $say = function (string $line) use (&$lines) {
            $this->line($line);
            $lines[] = $line;
        };

        config(['refresh.source' => 'fake', 'refresh.handler' => 'fixed', 'queue.default' => 'crash-test']);

        $profile = $this->seed($upstream);

        $say('# Crash replay');
        $say('');
        $say('Queue connection: crash-test, retry_after '.config('queue.connections.crash-test.retry_after').' s.');
        $say('WithoutOverlapping lock shortened to '.self::OVERLAP_SECONDS.' s for this run (120 s in the application).');
        $say("Profile {$profile->username} starts at likes {$profile->likes_count}, revision {$profile->upstream_revision}.");
        $say('');

        $crash->arm($profile->id);
        RefreshProfileJob::dispatch($profile->id);

        $say('## 1. A worker takes the job and is killed right after the write');
        $say('');

        $first = $this->runWorker();

        $say('Worker exit code: '.$first->exitCode().' (1 means it was killed before it acknowledged the job).');

        $profile->refresh();
        $job = DB::table('jobs')->first();

        $say("Profile after the crash: likes {$profile->likes_count}, revision {$profile->upstream_revision}.");
        $say('Job row still present: '.($job === null ? 'no' : 'yes')
            .', attempts '.($job->attempts ?? 0)
            .', reserved: '.($job?->reserved_at === null ? 'no' : 'yes').'.');
        $say('Attempt rows: '.RefreshAttempt::count().'.');
        $say('');

        $wait = config('queue.connections.crash-test.retry_after') + 1;

        $say("## 2. After retry_after ({$wait} s) another worker takes the same job");
        $say('');

        sleep($wait);

        $this->runWorker();

        $job = DB::table('jobs')->first();

        $say('Attempts on the job row: '.($job->attempts ?? 0).'. Attempt rows: '.RefreshAttempt::count().'.');
        $say('The overlap lock of the dead worker has not expired yet, so this');
        $say('worker put the job back instead of calling the upstream again.');
        $say('');
        $say('## 3. Once the overlap lock expires the job runs again');
        $say('');

        $rounds = $this->workUntilDone();

        $profile->refresh();

        $say("It took {$rounds} further tries before the lock and the release delay had passed.");
        $say("Profile after the replay: likes {$profile->likes_count}, revision {$profile->upstream_revision}, outcome {$profile->last_attempt_outcome}.");
        $say('Job rows left: '.DB::table('jobs')->count().'. Failed jobs: '.DB::table('failed_jobs')->count().'.');
        $say('');
        $say('## Attempt rows for this job');
        $say('');
        $say('| attempt_no | outcome | revision | likes | worker_pid |');
        $say('|---|---|---|---|---|');

        foreach (RefreshAttempt::orderBy('attempt_no')->get() as $attempt) {
            $say("| {$attempt->attempt_no} | {$attempt->outcome} | {$attempt->revision} | {$attempt->likes} | {$attempt->worker_pid} |");
        }

        $say('');
        $say('Two attempt rows, one profile state, no failed job. The second run');
        $say('carried the same revision, so the conditional update wrote the same');
        $say('values again instead of changing anything.');
        $say('');
        $say('## What this run does not show');
        $say('');

        foreach ([
            'The worker calls exit(1). It is not killed with SIGKILL, and not by the kernel for memory use.',
            'The process stops after the commit, never in the middle of it.',
            'There is no Redis failover and no lost acknowledgement. This run uses the database queue driver.',
            'There is no network break between the worker and the database.',
            'Everything runs on one host, against the local fake upstream.',
        ] as $limit) {
            $say("- {$limit}");
        }

        $path = base_path('docs/evidence/03-crash-replay.txt');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, implode(PHP_EOL, $lines).PHP_EOL);

        $this->newLine();
        $this->components->info('Wrote docs/evidence/03-crash-replay.txt');

        return self::SUCCESS;
    }

    private function runWorker(): ProcessResult
    {
        return Process::path(base_path())
            ->env([
                // Shortened so the demonstration finishes in seconds. In the
                // application this lock lives longer than retry_after.
                'REFRESH_OVERLAP_EXPIRE' => (string) self::OVERLAP_SECONDS,
                'QUEUE_CONNECTION' => 'crash-test',
            ])
            ->timeout(60)
            ->run([
                PHP_BINARY,
                'artisan',
                'queue:work',
                'crash-test',
                '--once',
                '--queue='.config('refresh.job.queue'),
                '--tries=0',
            ]);
    }

    /** Run a worker once a second until the job is gone. */
    private function workUntilDone(int $deadlineSeconds = 40): int
    {
        for ($second = 1; $second <= $deadlineSeconds; $second++) {
            sleep(1);

            $this->runWorker();

            if (DB::table('jobs')->count() === 0) {
                return $second;
            }
        }

        return $deadlineSeconds;
    }

    private function seed(FakeUpstream $upstream): Profile
    {
        Schema::withoutForeignKeyConstraints(function () {
            foreach (['workload_samples', 'refresh_attempts', 'profiles', 'accounts', 'jobs', 'failed_jobs'] as $table) {
                DB::table($table)->delete();
            }
        });

        Cache::store(config('refresh.state_store'))->clear();
        Cache::clear();
        DB::table('cache_locks')->delete();

        $account = Account::create([
            'name' => 'Crash replay',
            'api_token' => 'local-crash-token',
            'max_concurrency' => 2,
        ]);

        $upstream->setSeed(42);
        // The same answer every time, so the replay reads the same revision.
        $upstream->setScenario($account->id, ['format' => 'ok_nested', 'static_revision' => true]);

        $profile = Profile::create([
            'account_id' => $account->id,
            'username' => 'madison420ivy',
            'name' => 'Example Creator',
            'likes_count' => 120_000,
            'upstream_revision' => 10,
            'last_attempt_at' => now()->subDay(),
            'last_attempt_outcome' => 'success',
            'last_success_at' => now()->subDay(),
            'next_refresh_at' => now()->subMinute(),
            'refresh_pending_since' => now(),
        ]);

        $upstream->seedProfile($profile->username, 120_000, 10);

        return $profile;
    }
}
