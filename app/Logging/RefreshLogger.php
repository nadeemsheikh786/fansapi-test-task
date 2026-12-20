<?php

namespace App\Logging;

use Illuminate\Support\Facades\Log;

/**
 * One structured line per event on the "refresh" channel. The job middleware
 * fills the shared context once, so every line of one attempt can be found by
 * job_uuid or by profile_id.
 */
class RefreshLogger
{
    /** @var array<string, mixed> */
    private array $context = [];

    /** @param array<string, mixed> $context */
    public function withContext(array $context): void
    {
        $this->context = $context;
    }

    public function clearContext(): void
    {
        $this->context = [];
    }

    /** @param array<string, mixed> $fields */
    public function event(string $event, array $fields = [], string $level = 'info'): void
    {
        Log::channel('refresh')->log($level, $event, array_merge(
            $this->context,
            array_filter($fields, fn ($value) => $value !== null),
            ['event' => $event],
        ));
    }
}
