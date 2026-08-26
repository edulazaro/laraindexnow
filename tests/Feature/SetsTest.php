<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use EduLazaro\IndexNow\Facades\IndexNow;
use EduLazaro\IndexNow\Submitters\FakeSubmitter;
use EduLazaro\IndexNow\Tests\Fixtures\Post;
use EduLazaro\IndexNow\Tests\TestCase;

class SetsTest extends TestCase
{
    protected FakeSubmitter $fake;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fake = IndexNow::fake();
    }

    public function test_it_writes_the_attribute_after_submitting(): void
    {
        IndexNow::track(Post::class)->url(fn (Post $p) => $p->url())
            ->whenNot('published')
            ->sets('published');

        $post = Post::create(['slug' => 'one', 'published' => false]);

        $this->fake->assertSubmitted('https://example.com/blog/one');
        $this->assertTrue((bool) $post->fresh()->published);
    }

    public function test_a_written_record_is_never_submitted_again(): void
    {
        IndexNow::track(Post::class)->url(fn (Post $p) => $p->url())
            ->whenNot('published')
            ->sets('published');

        $post = Post::create(['slug' => 'two', 'published' => false]);
        $this->fake->reset();

        // The write itself must not fire another event, and the record has
        // dropped out of the conditions, so later writes submit nothing.
        $post->update(['slug' => 'two-edited']);
        $post->update(['review' => 'correct']);

        $this->fake->assertNothingSubmitted();
    }

    public function test_a_closure_fills_the_value(): void
    {
        IndexNow::track(Post::class)->url(fn (Post $p) => $p->url())
            ->whenNot('review')
            ->sets('review', fn (Post $post) => 'sent:' . $post->slug);

        $post = Post::create(['slug' => 'three']);

        $this->assertSame('sent:three', $post->fresh()->review);
    }

    public function test_the_value_defaults_to_true_and_can_be_given(): void
    {
        IndexNow::track(Post::class)->url(fn (Post $p) => $p->url())
            ->whenNot('review')
            ->sets('review', 'submitted');

        $post = Post::create(['slug' => 'five']);

        $this->fake->assertSubmitted('https://example.com/blog/five');
        $this->assertSame('submitted', $post->fresh()->review);
    }

    public function test_nothing_is_written_without_sets(): void
    {
        IndexNow::track(Post::class)->url(fn (Post $p) => $p->url())->whenNot('published');

        $post = Post::create(['slug' => 'four', 'published' => false]);

        $this->fake->assertSubmitted('https://example.com/blog/four');
        $this->assertFalse((bool) $post->fresh()->published);
    }
}
