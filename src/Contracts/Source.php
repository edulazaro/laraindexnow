<?php

namespace EduLazaro\IndexNow\Contracts;

use Carbon\CarbonImmutable;
use EduLazaro\IndexNow\Page;

/**
 * Somewhere pages come from that Eloquent events cannot see: scheduled content
 * whose date simply passes, Markdown files, a sitemap.
 */
interface Source
{
    /**
     * The pages that became public or changed from the given moment up to now.
     *
     * Never return a page whose change date is in the future: it is not public
     * yet, and announcing it would send the engines to a 404.
     *
     * @param CarbonImmutable $since
     * @return iterable<Page>
     */
    public function changedSince(CarbonImmutable $since): iterable;
}
