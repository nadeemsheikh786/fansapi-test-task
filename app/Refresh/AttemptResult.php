<?php

namespace App\Refresh;

readonly class AttemptResult
{
    public function __construct(
        public Outcome $outcome,
        public ?int $httpStatus = null,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
        public ?string $format = null,
        public ?int $revision = null,
        public ?int $likes = null,
        public ?int $retryDelaySeconds = null,
        public ?int $cooldownUntil = null,
    ) {}

    public function withRetryDelay(int $seconds, ?int $cooldownUntil = null): self
    {
        return new self(
            $this->outcome,
            $this->httpStatus,
            $this->errorCode,
            $this->errorMessage,
            $this->format,
            $this->revision,
            $this->likes,
            $seconds,
            $cooldownUntil ?? $this->cooldownUntil,
        );
    }
}
