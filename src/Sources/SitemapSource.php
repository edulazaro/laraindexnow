<?php

namespace EduLazaro\IndexNow\Sources;

use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use EduLazaro\IndexNow\Contracts\Source;
use EduLazaro\IndexNow\Exceptions\IndexNowException;
use EduLazaro\IndexNow\Page;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The URLs of a sitemap whose <lastmod> falls inside the window.
 *
 * Sitemap index files are followed. A URL with no <lastmod> is ignored: the
 * sitemap does not say when it changed, and guessing would announce the whole
 * site on every run.
 */
class SitemapSource implements Source
{
    /** How deep an index may nest. The protocol allows one level; a little more tolerates sloppy generators and stops a loop. */
    protected const MAX_DEPTH = 3;

    /**
     * Create the source.
     *
     * @param string $url
     * @return void
     */
    public function __construct(protected string $url)
    {
    }

    /**
     * The pages whose <lastmod> lies between the given moment and now.
     *
     * Throws when the sitemap cannot be fetched or read, so a broken sitemap is
     * reported rather than passing for a quiet day.
     *
     * @param CarbonImmutable $since
     * @return iterable<Page>
     */
    public function changedSince(CarbonImmutable $since): iterable
    {
        yield from $this->read($this->url, $since, CarbonImmutable::now(), 0, []);
    }

    /**
     * Read one sitemap, or every sitemap an index points to.
     *
     * @param string $url
     * @param CarbonImmutable $since
     * @param CarbonImmutable $until
     * @param int $depth
     * @param array<string, true> $visited
     * @return iterable<Page>
     */
    protected function read(string $url, CarbonImmutable $since, CarbonImmutable $until, int $depth, array $visited): iterable
    {
        if ($depth >= self::MAX_DEPTH || isset($visited[$url])) {
            return;
        }

        $visited[$url] = true;

        $document = $this->fetch($url);
        $root = $document->documentElement?->localName;

        if ($root === 'sitemapindex') {
            foreach ($this->entries($document, 'sitemap') as ['loc' => $loc]) {
                yield from $this->read($loc, $since, $until, $depth + 1, $visited);
            }

            return;
        }

        if ($root !== 'urlset') {
            throw new IndexNowException("The sitemap at [{$url}] is neither a <urlset> nor a <sitemapindex>.");
        }

        foreach ($this->entries($document, 'url') as ['loc' => $loc, 'lastmod' => $lastmod]) {
            $changedAt = $this->date($lastmod);

            if ($changedAt === null || $changedAt < $since || $changedAt > $until) {
                continue;
            }

            if (! preg_match('#^https?://#i', $loc)) {
                continue;
            }

            yield new Page($loc, $changedAt);
        }
    }

    /**
     * Fetch and parse a sitemap.
     *
     * @param string $url
     * @return DOMDocument
     */
    protected function fetch(string $url): DOMDocument
    {
        $response = Http::timeout((int) config('indexnow.timeout', 10))->get($url);

        if (! $response->successful()) {
            throw new IndexNowException("Could not fetch the sitemap [{$url}]: it answered {$response->status()}.");
        }

        $body = $response->body();

        // A .xml.gz sitemap comes through as it is stored.
        if (str_starts_with($body, "\x1f\x8b") && function_exists('gzdecode')) {
            $body = (string) gzdecode($body);
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $document = new DOMDocument();

            // No LIBXML_NOENT: entities are not expanded, and LIBXML_NONET keeps the parser off the network.
            if (! $document->loadXML($body, LIBXML_NONET | LIBXML_NOCDATA)) {
                throw new IndexNowException("The sitemap at [{$url}] is not valid XML.");
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $document;
    }

    /**
     * The <loc> and <lastmod> of every element with the given name, whatever
     * namespace the sitemap declares.
     *
     * @param DOMDocument $document
     * @param string $name
     * @return iterable<array{loc: string, lastmod: string|null}>
     */
    protected function entries(DOMDocument $document, string $name): iterable
    {
        foreach ($document->getElementsByTagNameNS('*', $name) as $element) {
            $loc = $this->child($element, 'loc');

            if ($loc === null) {
                continue;
            }

            yield ['loc' => $loc, 'lastmod' => $this->child($element, 'lastmod')];
        }
    }

    /**
     * The trimmed text of a direct child element.
     *
     * @param DOMElement $element
     * @param string $name
     * @return string|null
     */
    protected function child(DOMElement $element, string $name): ?string
    {
        foreach ($element->childNodes as $node) {
            if ($node instanceof DOMElement && $node->localName === $name) {
                $text = trim($node->textContent);

                return $text === '' ? null : $text;
            }
        }

        return null;
    }

    /**
     * A W3C datetime as a date. A day on its own reads as midnight UTC.
     * Anything unreadable counts as no <lastmod> at all.
     *
     * @param string|null $value
     * @return CarbonImmutable|null
     */
    protected function date(?string $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, 'UTC');
        } catch (Throwable) {
            return null;
        }
    }
}
