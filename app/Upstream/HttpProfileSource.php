<?php

namespace App\Upstream;

use App\Models\Profile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;

class HttpProfileSource implements ProfileSource
{
    public function fetch(Profile $profile): UpstreamResponse
    {
        $config = config('refresh.http');
        $startedAt = hrtime(true);

        try {
            $response = Http::withOptions(['stream' => true])
                ->connectTimeout($config['connect_timeout'])
                ->timeout($config['timeout'])
                ->withToken((string) $profile->account->api_token)
                ->acceptJson()
                ->get($this->url($profile->username));
        } catch (ConnectionException $e) {
            return UpstreamResponse::transportError(
                $this->transportErrorCode($e),
                $this->elapsedMs($startedAt),
            );
        }

        [$body, $truncated] = $this->readBounded(
            $response->toPsrResponse()->getBody(),
            $config['max_body_bytes'],
        );

        return UpstreamResponse::http(
            $response->status(),
            $body,
            $this->headerSubset($response->headers()),
            $this->elapsedMs($startedAt),
            $truncated,
        );
    }

    public function url(string $username): string
    {
        $path = str_replace('{username}', rawurlencode($username), config('refresh.http.path'));

        return rtrim(config('refresh.http.base_url'), '/').$path;
    }

    /**
     * Stop reading once the body passes the limit. A huge body is treated as
     * malformed, so a broken upstream cannot exhaust the worker memory.
     *
     * @return array{0: string, 1: bool}
     */
    private function readBounded(StreamInterface $stream, int $maxBytes): array
    {
        $body = '';

        while (! $stream->eof() && strlen($body) <= $maxBytes) {
            $chunk = $stream->read(8192);

            if ($chunk === '') {
                break;
            }

            $body .= $chunk;
        }

        if (strlen($body) > $maxBytes) {
            return [substr($body, 0, $maxBytes), true];
        }

        return [$body, false];
    }

    /**
     * @param  array<string, array<int, string>>  $headers
     * @return array<string, string>
     */
    private function headerSubset(array $headers): array
    {
        $subset = [];

        foreach (['Retry-After', 'Content-Type'] as $name) {
            foreach ($headers as $key => $values) {
                if (strcasecmp($key, $name) === 0 && $values !== []) {
                    $subset[$name] = (string) $values[0];
                }
            }
        }

        return $subset;
    }

    private function transportErrorCode(ConnectionException $e): string
    {
        return str_contains(strtolower($e->getMessage()), 'timed out')
            ? 'timeout'
            : 'connection_failed';
    }

    private function elapsedMs(int $startedAt): int
    {
        return (int) ((hrtime(true) - $startedAt) / 1_000_000);
    }
}
