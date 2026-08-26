<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use EduLazaro\IndexNow\Facades\IndexNow;
use EduLazaro\IndexNow\Submitters\FakeSubmitter;
use EduLazaro\IndexNow\Tests\Fixtures\Post;
use EduLazaro\IndexNow\Tests\TestCase;

class ObserverTest extends TestCase
{
    protected FakeSubmitter $fake;

    protected function setUp(): void
    {
        parent::setUp();

        IndexNow::track(Post::class)
            ->url(fn (Post $post) => $post->url())
            ->when(fn (Post $post) => $post->isPublished())
            ->ignoring(['views']);

        $this->fake = IndexNow::fake();
    }

    public function test_creating_a_draft_submits_nothing(): void
    {
        Post::create(['slug' => 'one', 'status' => 'draft']);

        $this->fake->assertNothingSubmitted();
    }

    public function test_creating_a_published_post_submits_its_url(): void
    {
        Post::create(['slug' => 'one', 'status' => 'published']);

        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_publishing_a_draft_submits_it(): void
    {
        $post = Post::create(['slug' => 'one', 'status' => 'draft']);

        $this->fake->assertNothingSubmitted();

        $post->update(['status' => 'published']);

        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_unpublishing_submits_so_the_url_is_recrawled(): void
    {
        $post = Post::create(['slug' => 'one', 'status' => 'published']);
        $this->fake->reset();

        $post->update(['status' => 'draft']);

        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_deleting_a_published_post_submits(): void
    {
        $post = Post::create(['slug' => 'one', 'status' => 'published']);
        $this->fake->reset();

        $post->delete();

        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_deleting_a_draft_submits_nothing(): void
    {
        $post = Post::create(['slug' => 'one', 'status' => 'draft']);

        $post->delete();

        $this->fake->assertNothingSubmitted();
    }

    public function test_restoring_a_published_post_submits(): void
    {
        $post = Post::create(['slug' => 'one', 'status' => 'published']);
        $post->delete();
        $this->fake->reset();

        $post->restore();

        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_an_ignored_attribute_is_not_a_content_change(): void
    {
        $post = Post::create(['slug' => 'one', 'status' => 'published']);
        $this->fake->reset();

        $post->update(['views' => 10]);

        $this->fake->assertNothingSubmitted();
    }

    public function test_a_real_edit_of_a_published_post_submits(): void
    {
        $post = Post::create(['slug' => 'one', 'status' => 'published']);
        $this->fake->reset();

        $post->update(['slug' => 'one-updated']);

        $this->fake->assertSubmitted('https://example.com/blog/one-updated');
    }

    public function test_changing_the_slug_submits_the_old_url_too(): void
    {
        $post = Post::create(['slug' => 'one', 'status' => 'published']);
        $this->fake->reset();

        $post->update(['slug' => 'two']);

        $this->fake->assertSubmitted('https://example.com/blog/two');
        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_an_untouched_draft_stays_silent_through_edits(): void
    {
        $post = Post::create(['slug' => 'one', 'status' => 'draft']);

        $post->update(['slug' => 'two']);

        $this->fake->assertNothingSubmitted();
    }

    public function test_affected_urls_travel_with_the_submission(): void
    {
        IndexNow::registrationFor(Post::class)
            ->affects(fn (Post $post) => ['https://example.com/blog']);

        Post::create(['slug' => 'one', 'status' => 'published']);

        $this->fake->assertSubmitted('https://example.com/blog');
    }

    public function test_submissions_can_be_suppressed(): void
    {
        IndexNow::withoutSubmissions(function () {
            Post::create(['slug' => 'one', 'status' => 'published']);
        });

        $this->fake->assertNothingSubmitted();
    }

    public function test_urls_outside_the_allowed_hosts_are_dropped(): void
    {
        IndexNow::registrationFor(Post::class)
            ->url(fn (Post $post) => 'https://somewhere-else.test/blog/' . $post->slug);

        Post::create(['slug' => 'one', 'status' => 'published']);

        $this->fake->assertNothingSubmitted();
    }
}
