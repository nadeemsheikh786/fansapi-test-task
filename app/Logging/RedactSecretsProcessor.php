<?php

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

class RedactSecretsProcessor implements ProcessorInterface
{
    public const MASK = '[redacted]';

    /** @var list<string> */
    private const SECRET_KEYS = [
        'authorization',
        'cookie',
        'set-cookie',
        'token',
        'api_token',
        'access_token',
        'refresh_token',
        'x-bc',
        'sign',
        'password',
        'secret',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            context: $this->scrub($record->context),
            extra: $this->scrub($record->extra),
        );
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function scrub(array $values, int $depth = 0): array
    {
        if ($depth > 16) {
            return $values;
        }

        foreach ($values as $key => $value) {
            if (is_string($key) && $this->isSecret($key)) {
                $values[$key] = self::MASK;

                continue;
            }

            if (is_array($value)) {
                $values[$key] = $this->scrub($value, $depth + 1);

                continue;
            }

            if (is_string($value)) {
                $values[$key] = $this->stripQueryString($value);
            }
        }

        return $values;
    }

    private function isSecret(string $key): bool
    {
        $key = strtolower($key);

        foreach (self::SECRET_KEYS as $secret) {
            if (str_contains($key, $secret)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A query string can carry a signature or a session value, so only the
     * path is kept.
     */
    private function stripQueryString(string $value): string
    {
        if (! preg_match('#^https?://#i', $value)) {
            return $value;
        }

        $parts = parse_url($value);

        if ($parts === false || ! isset($parts['host'])) {
            return $value;
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return ($parts['scheme'] ?? 'http').'://'.$parts['host'].$port.($parts['path'] ?? '');
    }
}
