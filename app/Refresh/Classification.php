<?php

namespace App\Refresh;

readonly class Classification
{
    public function __construct(
        public Outcome $outcome,
        public ?string $errorCode = null,
        public ?int $retryAfterSeconds = null,
    ) {}
}
