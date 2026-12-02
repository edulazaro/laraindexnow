<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use Carbon\CarbonImmutable;
use EduLazaro\IndexNow\Contracts\Source;
use EduLazaro\IndexNow\Facades\IndexNow;
use EduLazaro\IndexNow\Sources\LarablogSource;
use EduLazaro\IndexNow\Tests\DueTestCase;
use EduLazaro\Larablog\Larablog;
use EduLazaro\Larablog\LarablogServiceProvider;
use EduLazaro\Larablog\Post;
use EduLazaro\Laracards\LaracardsServiceProvider;
use Illuminate\Filesystem\Filesystem;

class LarablogSourceTest extends DueTestCase
{
    protected string $content;

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), LaracardsServiceProvider::class, LarablogServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $this->content = sys_get_temp_dir() . '/indexnow-larablog-' . uniqid();

        $app['config']->set('app.locale', 'en');
        $app['config']->set('larablog.collections.blog.path', $this->content);
        $app['config']->set('larablog.collections.blog.locales', ['en', 'es']);
        $app['config']->set('larablog.cache.enabled', false);
        $app['config']->set('indexnow.sources.larablog', true);
    }

    protected function defineRoutes($router): void
    {
        Larablog::routes('blog');
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Testbench answers requests as localhost, and Larablog builds absolute URLs from the request.
        $this->app['url']->forceRootUrl('https://example.com');
        $this->app['url']->forceScheme('https');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->content);

        parent::tearDown();
    }

    /**
     * Write one post file, the way Larablog reads them: a folder per post and a file per language.
     *
     * @param string $folder
     * @param string $locale
     * @param array<string, string> $meta Raw YAML values.
     * @return void
     */
    protected function writePost(string $folder, string $locale, array $meta): void
    {
        @mkdir("{$this->content}/{$folder}", 0777, true);

        $yaml = collect(['title' => "\"Post {$folder}\"", 'slug' => $folder . ($locale === 'es' ? '-es' : ''), ...$meta])
            ->map(fn ($value, $key) => "{$key}: {$value}")
            ->implode("\n");

        file_put_contents("{$this->content}/{$folder}/{$locale}.md", "---\n{$yaml}\n---\n\nBody.\n");
    }

    /**
     * @return array<string, string> url => change date
     */
    protected function pages(): array
    {
        $pages = [];

        foreach ((new LarablogSource())->changedSince(CarbonImmutable::now()->subHours(48)) as $page) {
            $pages[$page->url] = $page->changedAt->utc()->toDateTimeString();
        }

        ksort($pages);

        return $pages;
    }

    /**
     * Like pages(), through the source the manager builds, so a resolver given
     * with IndexNow::larablogUrls() applies.
     *
     * @return array<string, string> url => change date
     */
    protected function registeredPages(): array
    {
        $pages = [];

        foreach (IndexNow::sources()[0]->changedSince(CarbonImmutable::now()->subHours(48)) as $page) {
            $pages[$page->url] = $page->changedAt->utc()->toDateTimeString();
        }

        ksort($pages);

        return $pages;
    }

    public function test_it_is_registered_when_larablog_is_installed(): void
    {
        $this->assertInstanceOf(LarablogSource::class, IndexNow::sources()[0]);
        $this->assertInstanceOf(Source::class, IndexNow::sources()[0]);
    }

    public function test_the_application_can_say_how_a_post_is_addressed(): void
    {
        $this->writePost('fresh', 'en', ['date' => '"2026-12-02T06:00:00Z"']);

        IndexNow::larablogUrls(fn (Post $post) => 'https://example.com/' . $post->slug . '/');

        $this->assertSame([
            'https://example.com/blog' => '2026-12-02 06:00:00',
            'https://example.com/fresh/' => '2026-12-02 06:00:00',
        ], $this->registeredPages());
    }

    public function test_a_post_the_resolver_does_not_address_is_left_out(): void
    {
        $this->writePost('fresh', 'en', ['date' => '"2026-12-02T06:00:00Z"']);

        IndexNow::larablogUrls(fn (Post $post) => null);

        $this->assertSame([], $this->registeredPages());
    }

    public function test_it_can_be_switched_off_in_the_config(): void
    {
        config()->set('indexnow.sources.larablog', false);

        $this->assertSame([], IndexNow::sources());
    }

    public function test_a_published_post_is_returned_with_the_blog_index(): void
    {
        $this->writePost('fresh', 'en', ['date' => '"2026-12-02T06:00:00Z"']);

        $this->assertSame([
            'https://example.com/blog' => '2026-12-02 06:00:00',
            'https://example.com/blog/fresh' => '2026-12-02 06:00:00',
        ], $this->pages());
    }

    public function test_an_edit_inside_the_window_wins_over_the_old_publish_date(): void
    {
        $this->writePost('edited', 'en', ['date' => '"2026-10-01T06:00:00Z"', 'updated' => '"2026-12-01T10:00:00Z"']);
        $this->writePost('untouched', 'en', ['date' => '"2026-10-01T06:00:00Z"']);

        $this->assertSame([
            'https://example.com/blog' => '2026-12-01 10:00:00',
            'https://example.com/blog/edited' => '2026-12-01 10:00:00',
        ], $this->pages());
    }

    public function test_a_future_post_is_not_returned_even_when_previewing_scheduled_posts(): void
    {
        config()->set('larablog.show_scheduled', true);

        $this->writePost('tomorrow', 'en', ['date' => '"2026-12-03T06:00:00Z"']);

        $this->assertSame([], $this->pages());
    }

    public function test_a_post_scheduled_for_the_future_is_returned_once_its_date_passes(): void
    {
        $this->writePost('scheduled', 'en', ['date' => '"2026-12-02T18:00:00Z"']);

        $this->assertSame([], $this->pages());

        $this->at('2026-12-02 18:00:01');

        $this->assertSame('2026-12-02 18:00:00', $this->pages()['https://example.com/blog/scheduled']);
    }

    public function test_a_draft_is_not_returned_even_when_previewing_drafts(): void
    {
        config()->set('larablog.show_drafts', true);

        $this->writePost('wip', 'en', ['date' => '"2026-12-02T06:00:00Z"', 'draft' => 'true']);

        $this->assertSame([], $this->pages());
    }

    public function test_a_noindex_post_is_not_returned_under_either_spelling(): void
    {
        $this->writePost('flat', 'en', ['date' => '"2026-12-02T06:00:00Z"', 'noindex' => 'true']);
        $this->writePost('nested', 'en', ['date' => '"2026-12-02T06:00:00Z"', 'seo' => "\n  noindex: true"]);
        $this->writePost('indexed', 'en', ['date' => '"2026-12-02T05:00:00Z"', 'noindex' => 'false']);

        $this->assertSame([
            'https://example.com/blog' => '2026-12-02 05:00:00',
            'https://example.com/blog/indexed' => '2026-12-02 05:00:00',
        ], $this->pages());
    }

    public function test_the_index_is_not_returned_when_no_post_is(): void
    {
        $this->writePost('old', 'en', ['date' => '"2026-10-01T06:00:00Z"']);
        $this->writePost('flat', 'en', ['date' => '"2026-12-02T06:00:00Z"', 'noindex' => 'true']);

        $this->assertSame([], $this->pages());
    }

    public function test_every_language_has_its_own_post_and_index(): void
    {
        $this->writePost('moderation', 'en', ['date' => '"2026-12-02T06:00:00Z"']);
        $this->writePost('moderation', 'es', ['date' => '"2026-12-02T07:00:00Z"']);

        $this->assertSame([
            'https://example.com/blog' => '2026-12-02 06:00:00',
            'https://example.com/blog/moderation' => '2026-12-02 06:00:00',
            'https://example.com/es/blog' => '2026-12-02 07:00:00',
            'https://example.com/es/blog/moderation-es' => '2026-12-02 07:00:00',
        ], $this->pages());
    }

    public function test_the_index_carries_the_date_of_the_newest_post(): void
    {
        $this->writePost('first', 'en', ['date' => '"2026-12-01T06:00:00Z"']);
        $this->writePost('second', 'en', ['date' => '"2026-12-02T09:00:00Z"']);

        $this->assertSame('2026-12-02 09:00:00', $this->pages()['https://example.com/blog']);
    }

    public function test_a_site_with_no_collections_has_nothing_to_report(): void
    {
        config()->set('larablog.collections', []);

        $this->assertSame([], $this->pages());
    }
}
