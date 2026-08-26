<?php

namespace EduLazaro\IndexNow\Support;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;

/**
 * Holds URLs between the model event that produced them and the job that sends
 * them. Cache backed on purpose: losing the buffer means a page is indexed a
 * little later, which does not justify a table.
 */
class UrlBuffer
{
    /**
     * Create the buffer.
     *
     * @param Repository $cache
     * @param string $key
     * @param int $max
     * @return void
     */
    public function __construct(
        protected Repository $cache,
        protected string $key = 'indexnow:buffer',
        protected int $max = 10000,
    ) {
    }

    /**
     * Add URLs to the buffer, ignoring the ones already waiting.
     *
     * @param list<string> $urls
     * @return int URLs held after the push
     */
    public function push(array $urls): int
    {
        if ($urls === []) {
            return $this->count();
        }

        return $this->locked(function () use ($urls) {
            $buffered = array_values(array_unique(array_merge($this->read(), $urls)));

            if (count($buffered) > $this->max) {
                $buffered = array_slice($buffered, 0, $this->max);
            }

            $this->write($buffered);

            return count($buffered);
        });
    }

    /**
     * Atomically take everything currently buffered.
     *
     * @return list<string>
     */
    public function pull(): array
    {
        return $this->locked(function () {
            $buffered = $this->read();

            $this->cache->forget($this->key);

            return $buffered;
        });
    }

    /**
     * How many URLs are waiting.
     *
     * @return int
     */
    public function count(): int
    {
        return count($this->read());
    }

    /**
     * Whether the buffer has reached its ceiling.
     *
     * @return bool
     */
    public function full(): bool
    {
        return $this->count() >= $this->max;
    }

    /**
     * Discard everything waiting.
     *
     * @return void
     */
    public function clear(): void
    {
        $this->cache->forget($this->key);
    }

    /**
     * Read the buffer as it stands.
     *
     * @return list<string>
     */
    protected function read(): array
    {
        $buffered = $this->cache->get($this->key, []);

        return is_array($buffered) ? array_values($buffered) : [];
    }

    /**
     * Replace the buffer with the given URLs.
     *
     * @param list<string> $urls
     * @return void
     */
    protected function write(array $urls): void
    {
        $this->cache->forever($this->key, $urls);
    }

    /**
     * Serialise concurrent writers when the cache store supports locking, and
     * degrade to a plain read/write when it does not.
     *
     * @param callable $callback
     * @return mixed
     */
    protected function locked(callable $callback): mixed
    {
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            return $callback();
        }

        return $store->lock($this->key . ':lock', 10)->block(5, $callback);
    }
}
