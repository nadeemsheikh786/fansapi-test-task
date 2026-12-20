<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Profile;
use App\Refresh\Legacy\LegacyRefreshHandler;
use App\Refresh\ValidatingRefreshHandler;
use App\Upstream\UpstreamResponse;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Print what a handler stores for each case of the incident. The table in the
 * README comes from this command, so no number there is written by hand.
 */
class HandlerTable extends Command
{
    protected $signature = 'refresh:handler-table {--handler=fixed : legacy or fixed}';

    protected $description = 'Show what a refresh handler stores for each upstream case';

    public function handle(): int
    {
        $which = (string) $this->option('handler');

        if (! in_array($which, ['legacy', 'fixed'], true)) {
            $this->components->error("Unknown handler [{$which}]. Use legacy or fixed.");

            return self::FAILURE;
        }

        // Built from the option, not from the container, so REFRESH_HANDLER in
        // the environment cannot change what --handler asks for.
        $handler = $which === 'legacy'
            ? new LegacyRefreshHandler
            : app(ValidatingRefreshHandler::class);

        $this->line('# What the '.$which.' handler stores');
        $this->line('');
        $this->line('Generated with: php artisan refresh:handler-table --handler='.$which);
        $this->line('Every profile starts at likes 120000, revision 10.');
        $this->line('');

        DB::beginTransaction();

        try {
            $rows = [];

            foreach ($this->cases() as $label => $responses) {
                $profile = $this->freshProfile();
                $successBefore = $profile->last_success_at;

                foreach ($responses as $response) {
                    try {
                        $handler->handle($profile, $response);
                    } catch (\Throwable $e) {
                        $this->components->warn($label.': '.$e->getMessage());
                    }
                }

                $profile->refresh();

                $rows[] = [
                    $label,
                    $this->render($profile->likes_count),
                    $this->render($profile->upstream_revision),
                    $profile->last_attempt_outcome ?? 'null',
                    $profile->last_success_at > $successBefore ? 'yes' : 'no',
                ];
            }

            $this->line('| Case | Stored likes | Stored revision | last_attempt_outcome | Counted as success |');
            $this->line('|---|---|---|---|---|');

            foreach ($rows as $row) {
                $this->line('| '.implode(' | ', $row).' |');
            }
        } finally {
            DB::rollBack();
        }

        return self::SUCCESS;
    }

    /** @return array<string, list<UpstreamResponse>> */
    private function cases(): array
    {
        $path = base_path('tests/Fixtures/upstream/');

        return [
            'legacy 200, likes 120000, revision 10' => [
                UpstreamResponse::http(200, file_get_contents($path.'legacy_ok.json')),
            ],
            'nested 200, likes 121000, revision 11' => [
                UpstreamResponse::http(200, file_get_contents($path.'nested_ok.json')),
            ],
            '500 with an empty body' => [
                UpstreamResponse::http(500, ''),
            ],
            '429 without Retry-After' => [
                UpstreamResponse::http(429, ''),
            ],
            'revision 10 arrives after revision 11' => [
                UpstreamResponse::http(200, file_get_contents($path.'nested_ok.json')),
                UpstreamResponse::http(200, file_get_contents($path.'legacy_ok.json')),
            ],
            '200 with a nested body that has no likes' => [
                UpstreamResponse::http(200, file_get_contents($path.'nested_missing_likes.json')),
            ],
        ];
    }

    private function freshProfile(): Profile
    {
        $account = Account::firstOrCreate(
            ['name' => 'Evidence account'],
            ['api_token' => 'local-evidence-token', 'max_concurrency' => 2],
        );

        return Profile::create([
            'account_id' => $account->id,
            'username' => 'evidence_'.uniqid(),
            'name' => 'Example Creator',
            'likes_count' => 120_000,
            'upstream_revision' => 10,
            'last_attempt_at' => now()->subHours(2),
            'last_attempt_outcome' => 'success',
            'last_success_at' => now()->subHours(2),
            'next_refresh_at' => now(),
        ]);
    }

    private function render(?int $value): string
    {
        return $value === null ? 'null' : (string) $value;
    }
}
