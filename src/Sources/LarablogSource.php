<?php

namespace EduLazaro\IndexNow\Sources;

use Carbon\CarbonImmutable;
use Closure;
use EduLazaro\IndexNow\Contracts\Source;
use EduLazaro\IndexNow\Page;
use EduLazaro\Larablog\Blog;
use EduLazaro\Larablog\Larablog;
use EduLazaro\Larablog\Post;
use Illuminate\Support\Facades\Route;

/**
 * The Markdown posts of every Larablog collection and language that went
 * public or were edited inside the window.
 *
 * Markdown files produce no Eloquent event, and a post dated in the future goes
 * live only because its date arrives, so nothing else would announce either.
 *
 * Registered automatically when Larablog is installed, unless
 * `indexnow.sources.larablog` is false. Larablog is not a dependency of this
 * package: nothing here is loaded unless this source is used.
 */
class LarablogSource implements Source
{
    /**
     * @param (Closure(Post): (string|null))|null $url How to address a post. Without it,
     *        Larablog's own route. Return null to leave a post out.
     */
    public function __construct(protected ?Closure $url = null)
    {
    }

    /**
     * The pages of every collection and language.
     *
     * A post counts when it is published, is not a draft, is not marked
     * noindex and has a `date` or an `updated` inside the window. It is
     * announced as changed at the later of the two that fall inside it.
     *
     * When a language had at least one post, the blog's index in that
     * language is returned as well, changed when the newest of those posts
     * was: the listing shows them.
     *
     * Collections or languages whose routes are not registered are skipped, as
     * their posts have no address to announce, unless the application said how
     * to address a post with IndexNow::larablogUrls().
     *
     * @param CarbonImmutable $since
     * @return iterable<Page>
     */
    public function changedSince(CarbonImmutable $since): iterable
    {
        $until = CarbonImmutable::now();

        foreach (Larablog::collections() as $name => $blog) {
            /** @var array<string, CarbonImmutable> $latest */
            $latest = [];

            foreach ($blog->all() as $post) {
                if (! $this->eligible($post)) {
                    continue;
                }

                $changedAt = $this->changedAt($post, $since, $until);

                if ($changedAt === null) {
                    continue;
                }

                $url = $this->urlFor($name, $post);

                if ($url === null) {
                    continue;
                }

                yield new Page($url, $changedAt);

                if (! isset($latest[$post->locale]) || $changedAt > $latest[$post->locale]) {
                    $latest[$post->locale] = $changedAt;
                }
            }

            foreach ($latest as $locale => $changedAt) {
                if (Route::has(Blog::routeName($name, 'index', $locale))) {
                    yield new Page($blog->url('index', $locale), $changedAt);
                }
            }
        }
    }

    /**
     * Where a post lives. The application's resolver when there is one, which
     * is what a site serving its posts through its own routes needs, for
     * instance with a trailing slash Larablog's routes do not add: announcing
     * an address that redirects wastes the notice. Larablog's own route
     * otherwise, and nothing when that route is not registered.
     *
     * @param string $collection
     * @param Post $post
     * @return string|null
     */
    protected function urlFor(string $collection, Post $post): ?string
    {
        if ($this->url !== null) {
            $url = ($this->url)($post);

            return is_string($url) && trim($url) !== '' ? $url : null;
        }

        return Route::has(Blog::routeName($collection, 'show', $post->locale)) ? $post->url() : null;
    }

    /**
     * Whether a post is meant to be found: published for real, not a draft
     * (preview settings do not make a draft public), and not noindex.
     *
     * `noindex: true` and `seo: { noindex: true }` in the front matter both
     * mark a post as one to leave out. Larablog itself has no such field, so
     * both spellings in use are honoured.
     *
     * @param Post $post
     * @return bool
     */
    protected function eligible(Post $post): bool
    {
        if ($post->draft || ! $post->isPublished()) {
            return false;
        }

        foreach (['noindex', 'seo.noindex'] as $key) {
            if (filter_var($post->meta($key, false), FILTER_VALIDATE_BOOLEAN)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The later of the post's dates that lies inside the window.
     *
     * @param Post $post
     * @param CarbonImmutable $since
     * @param CarbonImmutable $until
     * @return CarbonImmutable|null
     */
    protected function changedAt(Post $post, CarbonImmutable $since, CarbonImmutable $until): ?CarbonImmutable
    {
        $inside = array_filter(
            [$post->date, $post->updated],
            static fn (?CarbonImmutable $date) => $date !== null && $date >= $since && $date <= $until,
        );

        return $inside === [] ? null : max($inside);
    }
}
