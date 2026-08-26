<?php

namespace EduLazaro\IndexNow\Support;

use Illuminate\Contracts\Cache\Repository;

/**
 * Short lived record of what has just been submitted, so a burst of events on
 * the same URL becomes one request. Not a record of what is indexed.
 */
class Dedupe
{
    /**
     * Create the window.
     *
     * @param Repository $cache
     * @param bool $enabled
     * @param int $ttl
     * @param string $prefix
     * @return void
     */
    public function __construct(
        protected Repository $cache,
        protected bool $enabled = true,
        protected int $ttl = 3600,
        protected string $prefix = 'indexnow:sent:',
    ) {
    }

    /**
     * Drop the URLs submitted recently enough to still be inside the window.
     *
     * @param list<string> $urls
     * @return list<string>
     */
    public function filter(array $urls): array
    {
        if (! $this->enabled) {
            return array_values($urls);
        }

        return array_values(array_filter($urls, fn ($url) => ! $this->cache->has($this->key($url))));
    }

    /**
     * Record URLs as just submitted.
     *
     * @param list<string> $urls
     * @return void
     */
    public function mark(array $urls): void
    {
        if (! $this->enabled || $this->ttl <= 0) {
            return;
        }

        foreach ($urls as $url) {
            $this->cache->put($this->key($url), true, $this->ttl);
        }
    }

    /**
     * Let URLs through again before the window is over.
     *
     * @param list<string> $urls
     * @return void
     */
    public function forget(array $urls): void
    {
        foreach ($urls as $url) {
            $this->cache->forget($this->key($url));
        }
    }

    /**
     * The cache key standing for one URL.
     *
     * @param string $url
     * @return string
     */
    protected function key(string $url): string
    {
        return $this->prefix . sha1($url);
    }
}
