<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use Carbon\CarbonImmutable;
use EduLazaro\IndexNow\Contracts\Source;
use EduLazaro\IndexNow\Facades\IndexNow;
use EduLazaro\IndexNow\Page;
use EduLazaro\IndexNow\Tests\DueTestCase;
use EduLazaro\IndexNow\Tests\Fixtures\Post;
use EduLazaro\IndexNow\Tests\Fixtures\ScheduledPost;
use LogicException;

class ModelSourceTest extends DueTestCase
{
    protected function window(): CarbonImmutable
    {
        return CarbonImmutable::now()->subHours(48);
    }

    /**
     * @return array<string, string> url => change date
     */
    protected function pages(Source $source): array
    {
        $pages = [];

        foreach ($source->changedSince($this->window()) as $page) {
            $this->assertInstanceOf(Page::class, $page);

            $pages[$page->url] = $page->changedAt->utc()->toDateTimeString();
        }

        ksort($pages);

        return $pages;
    }

    protected function track(): \EduLazaro\IndexNow\Registration
    {
        return IndexNow::track(ScheduledPost::class)->url(fn (ScheduledPost $post) => $post->url());
    }

    public function test_a_registration_with_publishes_at_is_a_source(): void
    {
        $this->assertSame([], IndexNow::sources());

        $this->track();

        $this->assertSame([], IndexNow::sources(), 'Without publishesAt() a registration is only an observer.');

        $this->track()->publishesAt('published_at');

        $this->assertCount(1, IndexNow::sources());
    }

    public function test_a_post_whose_date_passed_inside_the_window_is_returned(): void
    {
        IndexNow::withoutSubmissions(function () {
            ScheduledPost::create(['slug' => 'live', 'published_at' => '2026-12-02 06:00:00']);
            ScheduledPost::create(['slug' => 'old', 'published_at' => '2026-11-01 06:00:00']);
            ScheduledPost::create(['slug' => 'scheduled', 'published_at' => '2026-12-03 06:00:00']);
            ScheduledPost::create(['slug' => 'draft', 'published_at' => null]);
        });

        $this->track()->publishesAt('published_at');

        $this->assertSame(
            ['https://example.com/blog/live' => '2026-12-02 06:00:00'],
            $this->pages(IndexNow::sources()[0]),
        );
    }

    public function test_the_window_is_inclusive_of_now_and_never_reaches_past_it(): void
    {
        IndexNow::withoutSubmissions(function () {
            ScheduledPost::create(['slug' => 'now', 'published_at' => '2026-12-02 12:00:00']);
            ScheduledPost::create(['slug' => 'a-second-later', 'published_at' => '2026-12-02 12:00:01']);
        });

        $this->track()->publishesAt('published_at');

        $this->assertSame(['https://example.com/blog/now' => '2026-12-02 12:00:00'], $this->pages(IndexNow::sources()[0]));
    }

    public function test_changes_at_makes_an_edit_a_new_change_and_the_later_date_wins(): void
    {
        IndexNow::withoutSubmissions(function () {
            ScheduledPost::create(['slug' => 'edited', 'published_at' => '2026-12-01 09:00:00', 'content_updated_at' => '2026-12-02 08:00:00']);
            ScheduledPost::create(['slug' => 'old-publish', 'published_at' => '2026-10-01 09:00:00', 'content_updated_at' => '2026-12-02 07:00:00']);
            ScheduledPost::create(['slug' => 'edit-is-scheduled', 'published_at' => '2026-12-01 09:00:00', 'content_updated_at' => '2026-12-05 07:00:00']);
            ScheduledPost::create(['slug' => 'untouched', 'published_at' => '2026-10-01 09:00:00', 'content_updated_at' => '2026-10-02 09:00:00']);
        });

        $this->track()->publishesAt('published_at')->changesAt('content_updated_at');

        $this->assertSame([
            'https://example.com/blog/edit-is-scheduled' => '2026-12-01 09:00:00',
            'https://example.com/blog/edited' => '2026-12-02 08:00:00',
            'https://example.com/blog/old-publish' => '2026-12-02 07:00:00',
        ], $this->pages(IndexNow::sources()[0]));
    }

    public function test_the_conditions_of_the_registration_exclude_records(): void
    {
        IndexNow::withoutSubmissions(function () {
            ScheduledPost::create(['slug' => 'approved', 'status' => 'published', 'review' => 'correct', 'published_at' => '2026-12-02 06:00:00']);
            ScheduledPost::create(['slug' => 'wrong-status', 'status' => 'draft', 'review' => 'correct', 'published_at' => '2026-12-02 06:00:00']);
            ScheduledPost::create(['slug' => 'wrong-review', 'status' => 'published', 'review' => 'pending', 'published_at' => '2026-12-02 06:00:00']);
        });

        $this->track()
            ->when('status', 'published')
            ->when(fn (ScheduledPost $post) => $post->review === 'correct')
            ->publishesAt('published_at');

        $this->assertSame(['https://example.com/blog/approved'], array_keys($this->pages(IndexNow::sources()[0])));
    }

    public function test_a_url_that_resolves_to_null_is_skipped(): void
    {
        IndexNow::withoutSubmissions(function () {
            ScheduledPost::create(['slug' => 'one', 'published_at' => '2026-12-02 06:00:00']);
            ScheduledPost::create(['slug' => 'two', 'published_at' => '2026-12-02 06:00:00']);
        });

        IndexNow::track(ScheduledPost::class)
            ->url(fn (ScheduledPost $post) => $post->slug === 'one' ? $post->url() : null)
            ->publishesAt('published_at');

        $this->assertSame(['https://example.com/blog/one'], array_keys($this->pages(IndexNow::sources()[0])));
    }

    public function test_affected_urls_are_returned_with_the_same_date(): void
    {
        IndexNow::withoutSubmissions(fn () => ScheduledPost::create(['slug' => 'one', 'published_at' => '2026-12-02 06:00:00']));

        $this->track()->affects('https://example.com/blog')->publishesAt('published_at');

        $this->assertSame([
            'https://example.com/blog' => '2026-12-02 06:00:00',
            'https://example.com/blog/one' => '2026-12-02 06:00:00',
        ], $this->pages(IndexNow::sources()[0]));
    }

    public function test_soft_deleted_records_are_not_returned(): void
    {
        IndexNow::withoutSubmissions(function () {
            ScheduledPost::create(['slug' => 'gone', 'published_at' => '2026-12-02 06:00:00'])->delete();
        });

        $this->track()->publishesAt('published_at');

        $this->assertSame([], $this->pages(IndexNow::sources()[0]));
    }

    public function test_it_reads_dates_the_model_does_not_cast(): void
    {
        IndexNow::withoutSubmissions(fn () => Post::create(['slug' => 'plain', 'published_at' => '2026-12-02 06:00:00']));

        IndexNow::track(Post::class)->url(fn (Post $post) => $post->url())->publishesAt('published_at');

        $this->assertSame(['https://example.com/blog/plain' => '2026-12-02 06:00:00'], $this->pages(IndexNow::sources()[0]));
    }

    public function test_it_walks_more_records_than_one_chunk(): void
    {
        IndexNow::withoutSubmissions(function () {
            foreach (range(1, 1200) as $number) {
                ScheduledPost::insert(['slug' => "post-{$number}", 'published_at' => '2026-12-02 06:00:00']);
            }
        });

        $this->track()->publishesAt('published_at');

        $this->assertCount(1200, $this->pages(IndexNow::sources()[0]));
    }

    public function test_changes_at_without_publishes_at_is_reported(): void
    {
        $this->track()->changesAt('content_updated_at');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('needs publishesAt()');

        IndexNow::sources();
    }

    public function test_the_observer_flow_is_untouched_by_publishes_at(): void
    {
        $fake = IndexNow::fake();

        $this->track()->publishesAt('published_at')->when('status', 'published');

        ScheduledPost::create(['slug' => 'now', 'status' => 'published', 'published_at' => '2026-12-02 06:00:00']);

        $fake->assertSubmitted('https://example.com/blog/now');
    }
}
