<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use EduLazaro\IndexNow\Facades\IndexNow;
use EduLazaro\IndexNow\Submitters\FakeSubmitter;
use EduLazaro\IndexNow\Tests\Fixtures\CastPost;
use EduLazaro\IndexNow\Tests\TestCase;

/**
 * A cast that hydrates an object: `datetime`, `collection`, anything custom.
 *
 * Eloquent builds a separate instance for each of the two states of a record,
 * so asking whether they are the same instance is always answered no, and a
 * condition on such an attribute would fire on every write without the value
 * having moved.
 */
class CastObjectColumnTest extends TestCase
{
    protected FakeSubmitter $fake;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fake = IndexNow::fake();
    }

    protected function track(): \EduLazaro\IndexNow\Registration
    {
        return IndexNow::track(CastPost::class)->url(fn (CastPost $post) => $post->url());
    }

    public function test_rewriting_a_date_with_the_same_value_is_not_a_change(): void
    {
        $this->track()->whenChanged('published_at');

        $post = CastPost::create(['slug' => 'hello', 'published_at' => '2026-08-01 10:00:00']);
        $this->fake->reset();

        // A write that touches something else and rewrites the date with what
        // it already held. This is the shape of a batch job that re-saves every
        // record: the date has not moved, so nothing should be submitted.
        $post->views = 1;
        $post->published_at = '2026-08-01 10:00:00';
        $post->save();

        $this->fake->assertNothingSubmitted();
    }

    public function test_moving_a_date_is_a_change(): void
    {
        $this->track()->whenChanged('published_at');

        $post = CastPost::create(['slug' => 'hello', 'published_at' => '2026-08-01 10:00:00']);
        $this->fake->reset();

        $post->published_at = '2026-08-02 10:00:00';
        $post->save();

        $this->fake->assertSubmitted('https://example.com/blog/hello');
    }

    public function test_rewriting_a_collection_with_the_same_items_is_not_a_change(): void
    {
        $this->track()->whenChanged('tags');

        $post = CastPost::create(['slug' => 'hello', 'tags' => ['laravel', 'seo']]);
        $this->fake->reset();

        $post->views = 1;
        $post->tags = ['laravel', 'seo'];
        $post->save();

        $this->fake->assertNothingSubmitted();
    }

    public function test_editing_a_collection_is_a_change(): void
    {
        $this->track()->whenChanged('tags');

        $post = CastPost::create(['slug' => 'hello', 'tags' => ['laravel', 'seo']]);
        $this->fake->reset();

        $post->tags = ['laravel', 'seo', 'indexnow'];
        $post->save();

        $this->fake->assertSubmitted('https://example.com/blog/hello');
    }

    public function test_clearing_a_date_is_a_change(): void
    {
        $this->track()->whenChanged('published_at');

        $post = CastPost::create(['slug' => 'hello', 'published_at' => '2026-08-01 10:00:00']);
        $this->fake->reset();

        // Only one side is an object here, so the strict comparison still
        // applies and null is not a date.
        $post->published_at = null;
        $post->save();

        $this->fake->assertSubmitted('https://example.com/blog/hello');
    }
}
