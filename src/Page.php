<?php

namespace EduLazaro\IndexNow;

use Carbon\CarbonImmutable;

/**
 * A public address and the moment its content last changed, as reported by a
 * source.
 */
final class Page
{
    /**
     * Create a page.
     *
     * @param string $url An absolute URL.
     * @param CarbonImmutable $changedAt
     * @return void
     */
    public function __construct(
        public readonly string $url,
        public readonly CarbonImmutable $changedAt,
    ) {
    }

    /**
     * The lower cased host of the URL, or an empty string when it has none.
     *
     * @return string
     */
    public function host(): string
    {
        return strtolower((string) parse_url($this->url, PHP_URL_HOST));
    }
}
