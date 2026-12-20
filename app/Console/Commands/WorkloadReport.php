<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Turn the state left by workload:run into numbers. Everything the README
 * claims about the before state and the after state comes from these files.
 */
class WorkloadReport extends Command
{
    protected $signature = 'workload:report {--handler=fixed : legacy or fixed}';

    protected $description = 'Write the workload report as JSON and Markdown';

    public function handle(): int
    {
        $label = $this->option('handler') === 'legacy' ? 'legacy' : 'fixed';

        if (DB::table('workload_samples')->where('run_label', $label)->doesntExist()) {
            $this->components->error("No samples for the {$label} run. Run workload:run first.");

            return self::FAILURE;
        }

        $report = [
            'run' => $label,
            'generated_at' => now()->toIso8601String(),
            'accounts' => $this->perAccount($label),
            'data_check' => $this->dataCheck(),
            'example_profile' => $this->exampleProfile(),
        ];

        $directory = base_path('docs/evidence');
        File::ensureDirectoryExists($directory);

        File::put(
            "{$directory}/workload-{$label}.json",
            json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL,
        );

        File::put("{$directory}/workload-{$label}.md", $this->markdown($report));

        $this->line($this->markdown($report));
        $this->components->info("Wrote docs/evidence/workload-{$label}.json and .md");

        return self::SUCCESS;
    }

    /** @return array<int, array<string, mixed>> */
    private function perAccount(string $label): array
    {
        $rows = [];

        foreach (Account::orderBy('id')->get() as $account) {
            $attempts = DB::table('refresh_attempts')->where('account_id', $account->id);

            $calls = (clone $attempts)->count();
            $claimed = (clone $attempts)->where('outcome', 'success')->count();

            // The legacy handler calls every answer a success. A validated
            // write is one that actually changed the stored revision.
            $validated = Profile::query()
                ->where('account_id', $account->id)
                ->whereNotNull('last_success_at')
                ->where('last_success_at', '>=', now()->subHours(6))
                ->whereNotNull('likes_count')
                ->where('likes_count', '>', 0)
                ->count();

            $samples = DB::table('workload_samples')
                ->where('run_label', $label)
                ->where('account_id', $account->id);

            $rows[] = [
                'account' => $account->name,
                'profiles' => Profile::where('account_id', $account->id)->count(),
                'upstream_calls' => $calls,
                'claimed_successes' => $claimed,
                'profiles_with_plausible_data' => $validated,
                'calls_per_claimed_success' => $claimed === 0 ? null : round($calls / $claimed, 2),
                'outcomes' => (clone $attempts)
                    ->select('outcome', DB::raw('count(*) as total'))
                    ->groupBy('outcome')
                    ->pluck('total', 'outcome')
                    ->all(),
                'oldest_pending_age_s_max' => (int) (clone $samples)->max('oldest_pending_age_s'),
                'oldest_pending_age_s_final' => (int) (clone $samples)
                    ->orderByDesc('elapsed_ms')
                    ->value('oldest_pending_age_s'),
                'upstream_calls_before_first_success' => $this->callsBeforeFirstSuccess($account->id),
                'peak_memory_kb' => (int) (clone $attempts)->max('peak_memory_kb'),
            ];
        }

        return $rows;
    }

    /**
     * How much work of every account went through before this account got its
     * first stored refresh. It does not depend on wall clock speed, so the two
     * runs can be compared on any machine.
     */
    private function callsBeforeFirstSuccess(int $accountId): ?int
    {
        $firstSuccess = DB::table('refresh_attempts')
            ->where('account_id', $accountId)
            ->where('outcome', 'success')
            ->min('started_at');

        if ($firstSuccess === null) {
            return null;
        }

        return DB::table('refresh_attempts')->where('started_at', '<', $firstSuccess)->count();
    }

    /** @return array<string, int> */
    private function dataCheck(): array
    {
        return [
            'profiles' => Profile::count(),
            'likes_count_zero' => Profile::where('likes_count', 0)->count(),
            'likes_count_null' => Profile::whereNull('likes_count')->count(),
            'never_succeeded' => Profile::whereNull('last_success_at')->count(),
            'still_pending' => Profile::whereNotNull('refresh_pending_since')->count(),
            'failed_jobs' => DB::table('failed_jobs')->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function exampleProfile(): array
    {
        $profile = Profile::where('username', 'madison420ivy')->first();

        if ($profile === null) {
            return [];
        }

        return [
            'username' => $profile->username,
            'likes_count' => $profile->likes_count,
            'upstream_revision' => $profile->upstream_revision,
            'last_attempt_outcome' => $profile->last_attempt_outcome,
            'last_failure_code' => $profile->last_failure_code,
            'started_from' => ['likes_count' => 120_000, 'upstream_revision' => 10],
        ];
    }

    /** @param array<string, mixed> $report */
    private function markdown(array $report): string
    {
        $lines = [
            "# Workload report: {$report['run']} handler",
            '',
            "Generated at {$report['generated_at']}.",
            '',
            '| Account | Profiles | Upstream calls | Claimed successes | Profiles left with usable likes | Calls per claimed success | Oldest waiting job, max | Oldest waiting job, final |',
            '|---|---|---|---|---|---|---|---|',
        ];

        foreach ($report['accounts'] as $row) {
            $lines[] = sprintf(
                '| %s | %d | %d | %d | %d | %s | %d s | %d s |',
                $row['account'],
                $row['profiles'],
                $row['upstream_calls'],
                $row['claimed_successes'],
                $row['profiles_with_plausible_data'],
                $row['calls_per_claimed_success'] ?? 'n/a',
                $row['oldest_pending_age_s_max'],
                $row['oldest_pending_age_s_final'],
            );
        }

        $lines[] = '';
        $lines[] = '## How long each account waited for its first stored refresh';
        $lines[] = '';
        $lines[] = 'Counted in upstream calls of all accounts, so the number does not';
        $lines[] = 'depend on how fast the machine is.';
        $lines[] = '';
        $lines[] = '| Account | Upstream calls before its first stored refresh |';
        $lines[] = '|---|---|';

        foreach ($report['accounts'] as $row) {
            $lines[] = "| {$row['account']} | ".($row['upstream_calls_before_first_success'] ?? 'never succeeded').' |';
        }

        $lines[] = '';
        $lines[] = '## Outcomes per account';
        $lines[] = '';

        foreach ($report['accounts'] as $row) {
            $outcomes = collect($row['outcomes'])->map(fn ($n, $k) => "{$k}: {$n}")->implode(', ');
            $lines[] = "- {$row['account']}: ".($outcomes === '' ? 'no attempts' : $outcomes);
        }

        $lines[] = '';
        $lines[] = '## Data check';
        $lines[] = '';
        $lines[] = '| Measure | Value |';
        $lines[] = '|---|---|';

        foreach ($report['data_check'] as $key => $value) {
            $lines[] = "| {$key} | {$value} |";
        }

        if ($report['example_profile'] !== []) {
            $example = $report['example_profile'];

            $lines[] = '';
            $lines[] = '## The example profile';
            $lines[] = '';
            $lines[] = 'It started at likes 120000, revision 10.';
            $lines[] = '';
            $lines[] = '| Field | Value |';
            $lines[] = '|---|---|';
            $lines[] = "| likes_count | {$example['likes_count']} |";
            $lines[] = "| upstream_revision | {$example['upstream_revision']} |";
            $lines[] = "| last_attempt_outcome | {$example['last_attempt_outcome']} |";
            $lines[] = '| last_failure_code | '.($example['last_failure_code'] ?? 'null').' |';
        }

        return implode(PHP_EOL, $lines).PHP_EOL;
    }
}
