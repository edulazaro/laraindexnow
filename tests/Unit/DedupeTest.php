<?php

namespace EduLazaro\IndexNow\Tests\Unit;

use EduLazaro\IndexNow\Support\Dedupe;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use PHPUnit\Framework\TestCase;

class DedupeTest extends TestCase
{
    public function test_it_filters_out_recently_submitted_urls(): void
    {
        $dedupe = new Dedupe(new Repository(new ArrayStore()));

        $dedupe->mark(['https://a.test/one']);

        $this->assertSame(
            ['https://a.test/two'],
            $dedupe->filter(['https://a.test/one', 'https://a.test/two']),
        );
    }

    public function test_it_can_be_disabled(): void
    {
        $dedupe = new Dedupe(new Repository(new ArrayStore()), enabled: false);

        $dedupe->mark(['https://a.test/one']);

        $this->assertSame(['https://a.test/one'], $dedupe->filter(['https://a.test/one']));
    }

    public function test_forgetting_lets_a_url_through_again(): void
    {
        $dedupe = new Dedupe(new Repository(new ArrayStore()));

        $dedupe->mark(['https://a.test/one']);
        $dedupe->forget(['https://a.test/one']);

        $this->assertSame(['https://a.test/one'], $dedupe->filter(['https://a.test/one']));
    }
}
