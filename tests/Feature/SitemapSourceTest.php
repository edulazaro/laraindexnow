<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use Carbon\CarbonImmutable;
use EduLazaro\IndexNow\Exceptions\IndexNowException;
use EduLazaro\IndexNow\Facades\IndexNow;
use EduLazaro\IndexNow\Sources\SitemapSource;
use EduLazaro\IndexNow\Tests\DueTestCase;
use Illuminate\Support\Facades\Http;

class SitemapSourceTest extends DueTestCase
{
    protected const NS = 'xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';

    protected function urlset(string ...$urls): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><urlset ' . self::NS . '>' . implode('', $urls) . '</urlset>';
    }

    protected function url(string $loc, ?string $lastmod = null): string
    {
        return '<url><loc>' . $loc . '</loc>' . ($lastmod ? "<lastmod>{$lastmod}</lastmod>" : '') . '</url>';
    }

    /**
     * @return array<string, string> url => change date
     */
    protected function pages(string $sitemap): array
    {
        $pages = [];

        foreach ((new SitemapSource($sitemap))->changedSince(CarbonImmutable::now()->subHours(48)) as $page) {
            $pages[$page->url] = $page->changedAt->utc()->toDateTimeString();
        }

        ksort($pages);

        return $pages;
    }

    public function test_it_returns_the_urls_whose_lastmod_is_in_the_window(): void
    {
        Http::fake(['example.com/sitemap.xml' => Http::response($this->urlset(
            $this->url('https://example.com/recent', '2026-12-02T08:30:00+00:00'),
            $this->url('https://example.com/zulu', '2026-12-01T20:00:00Z'),
            $this->url('https://example.com/day-only', '2026-12-01'),
            $this->url('https://example.com/old', '2026-10-01'),
            $this->url('https://example.com/future', '2026-12-09T08:30:00+00:00'),
        ))]);

        $this->assertSame([
            'https://example.com/day-only' => '2026-12-01 00:00:00',
            'https://example.com/recent' => '2026-12-02 08:30:00',
            'https://example.com/zulu' => '2026-12-01 20:00:00',
        ], $this->pages('https://example.com/sitemap.xml'));
    }

    public function test_urls_without_a_lastmod_are_ignored(): void
    {
        Http::fake(['example.com/sitemap.xml' => Http::response($this->urlset(
            $this->url('https://example.com/dated', '2026-12-02'),
            $this->url('https://example.com/undated'),
            $this->url('https://example.com/garbled', 'last tuesday-ish'),
        ))]);

        $this->assertSame(['https://example.com/dated' => '2026-12-02 00:00:00'], $this->pages('https://example.com/sitemap.xml'));
    }

    public function test_it_follows_a_sitemap_index(): void
    {
        $index = '<?xml version="1.0" encoding="UTF-8"?><sitemapindex ' . self::NS . '>'
            . '<sitemap><loc>https://example.com/posts.xml</loc></sitemap>'
            . '<sitemap><loc>https://example.com/pages.xml</loc><lastmod>2026-12-02</lastmod></sitemap>'
            . '</sitemapindex>';

        Http::fake([
            'example.com/sitemap.xml' => Http::response($index),
            'example.com/posts.xml' => Http::response($this->urlset(
                $this->url('https://example.com/post-1', '2026-12-02T01:00:00Z'),
                $this->url('https://example.com/post-2'),
            )),
            'example.com/pages.xml' => Http::response($this->urlset(
                $this->url('https://example.com/about', '2026-12-01T01:00:00Z'),
            )),
        ]);

        $this->assertSame([
            'https://example.com/about' => '2026-12-01 01:00:00',
            'https://example.com/post-1' => '2026-12-02 01:00:00',
        ], $this->pages('https://example.com/sitemap.xml'));
    }

    public function test_an_index_that_points_at_itself_does_not_loop(): void
    {
        $index = '<?xml version="1.0"?><sitemapindex ' . self::NS . '><sitemap><loc>https://example.com/sitemap.xml</loc></sitemap></sitemapindex>';

        Http::fake(['example.com/sitemap.xml' => Http::response($index)]);

        $this->assertSame([], $this->pages('https://example.com/sitemap.xml'));
        Http::assertSentCount(1);
    }

    public function test_it_reads_a_sitemap_that_carries_extension_elements(): void
    {
        $xml = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">'
            . '<url><loc>https://example.com/en</loc><lastmod>2026-12-02</lastmod>'
            . '<xhtml:link rel="alternate" hreflang="es" href="https://example.com/es"/></url></urlset>';

        Http::fake(['example.com/sitemap.xml' => Http::response($xml)]);

        $this->assertSame(['https://example.com/en' => '2026-12-02 00:00:00'], $this->pages('https://example.com/sitemap.xml'));
    }

    public function test_a_sitemap_that_cannot_be_fetched_is_an_error(): void
    {
        Http::fake(['example.com/sitemap.xml' => Http::response('', 500)]);

        $this->expectException(IndexNowException::class);
        $this->expectExceptionMessage('answered 500');

        $this->pages('https://example.com/sitemap.xml');
    }

    public function test_something_that_is_not_a_sitemap_is_an_error(): void
    {
        Http::fake(['example.com/sitemap.xml' => Http::response('<html><body>Not found, but 200</body></html>')]);

        $this->expectException(IndexNowException::class);

        $this->pages('https://example.com/sitemap.xml');
    }

    public function test_broken_xml_is_an_error(): void
    {
        Http::fake(['example.com/sitemap.xml' => Http::response('<urlset><url>')]);

        $this->expectException(IndexNowException::class);
        $this->expectExceptionMessage('not valid XML');

        $this->pages('https://example.com/sitemap.xml');
    }

    public function test_the_facade_registers_a_sitemap_as_a_source(): void
    {
        IndexNow::sitemap('https://example.com/sitemap.xml');

        $this->assertInstanceOf(SitemapSource::class, IndexNow::sources()[0]);
    }
}
