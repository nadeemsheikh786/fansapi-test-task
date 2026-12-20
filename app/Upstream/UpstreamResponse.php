<?php

namespace App\Upstream;

readonly class UpstreamResponse
{
    /**
     * @param  array<string, string>  $headers  only the headers the classifier reads
     */
    private function __construct(
        public ?int $status,
        public string $body,
        public array $headers,
        public int $durationMs,
        public bool $bodyTruncated = false,
        public ?string $transportError = null,
    ) {}

    /** @param array<string, string> $headers */
    public static function http(
        int $status,
        string $body,
        array $headers = [],
        int $durationMs = 0,
        bool $bodyTruncated = false,
    ): self {
        return new self($status, $body, $headers, $durationMs, $bodyTruncated);
    }

    public static function transportError(string $error, int $durationMs = 0): self
    {
        return new self(null, '', [], $durationMs, false, $error);
    }

    public function failedToConnect(): bool
    {
        return $this->transportError !== null;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }
}
