<?php

namespace EduLazaro\IndexNow\Tests\Unit;

use EduLazaro\IndexNow\Support\UrlBuffer;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use PHPUnit\Framework\TestCase;

class UrlBufferTest extends TestCase
{
    protected function buffer(int $max = 10000): UrlBuffer
    {
        return new UrlBuffer(new Repository(new ArrayStore()), 'indexnow:buffer', $max);
    }

    public function test_it_holds_and_releases_urls(): void
    {
        $buffer = $this->buffer();

        $buffer->push(['https://a.test/one', 'https://a.test/two']);

        $this->assertSame(2, $buffer->count());
        $this->assertSame(['https://a.test/one', 'https://a.test/two'], $buffer->pull());
        $this->assertSame(0, $buffer->count());
    }

    public function test_it_does_not_hold_the_same_url_twice(): void
    {
        $buffer = $this->buffer();

        $buffer->push(['https://a.test/one']);
        $buffer->push(['https://a.test/one', 'https://a.test/two']);

        $this->assertSame(2, $buffer->count());
    }

    public function test_it_stops_growing_at_the_limit(): void
    {
        $buffer = $this->buffer(max: 3);

        $buffer->push(['a', 'b', 'c', 'd', 'e']);

        $this->assertSame(3, $buffer->count());
        $this->assertTrue($buffer->full());
    }

    public function test_pulling_an_empty_buffer_is_harmless(): void
    {
        $this->assertSame([], $this->buffer()->pull());
    }
}
