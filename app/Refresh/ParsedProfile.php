<?php

namespace App\Refresh;

readonly class ParsedProfile
{
    /**
     * @param  'legacy'|'nested'  $format
     * @param  array<string, string|int>  $fields  optional columns the upstream sent
     * @param  list<string>  $warnings  optional fields that were dropped
     */
    public function __construct(
        public int $likes,
        public int $revision,
        public string $format,
        public array $fields = [],
        public array $warnings = [],
    ) {}
}
