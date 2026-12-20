<?php

namespace App\Support;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Short lived state that must not cost a database write: account cooldown,
 * per-account concurrency slots and fake upstream scenarios.
 *
 * The store is Redis in production and the array store in tests. Deadlines are
 * kept as an absolute unix timestamp inside the value, because a cache store
 * does not expose the remaining lifetime of a key in a portable way.
 */
class StateStore
{
    public function __construct(private readonly Repository $cache) {}

    public static function make(): self
    {
        return new self(Cache::store(config('refresh.state_store')));
    }

    public function repository(): Repository
    {
        return $this->cache;
    }

    public function deadline(string $key, int $untilTimestamp): void
    {
        $seconds = max(1, $untilTimestamp - time());

        $this->cache->put($key, $untilTimestamp, $seconds);
    }

    /**
     * The deadline stored under the key, or null when it is absent or past.
     */
    public function deadlineOf(string $key): ?int
    {
        $value = $this->cache->get($key);

        if (! is_int($value) || $value <= time()) {
            return null;
        }

        return $value;
    }

    public function secondsLeft(string $key): int
    {
        $deadline = $this->deadlineOf($key);

        return $deadline === null ? 0 : $deadline - time();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->cache->get($key, $default);
    }

    public function put(string $key, mixed $value, ?int $seconds = null): void
    {
        $seconds === null
            ? $this->cache->forever($key, $value)
            : $this->cache->put($key, $value, $seconds);
    }

    public function forget(string $key): void
    {
        $this->cache->forget($key);
    }

    public function increment(string $key, int $by = 1): int
    {
        $this->cache->add($key, 0, 86400);

        return (int) $this->cache->increment($key, $by);
    }

    public function lock(string $name, int $seconds): Lock
    {
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            throw new \RuntimeException('The state store does not support locks.');
        }

        return $store->lock($name, $seconds);
    }
}
