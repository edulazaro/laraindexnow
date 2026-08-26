<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use EduLazaro\IndexNow\Facades\IndexNow;
use EduLazaro\IndexNow\Submitters\FakeSubmitter;
use EduLazaro\IndexNow\Tests\Fixtures\Post;
use EduLazaro\IndexNow\Tests\TestCase;

class IncrementsTest extends TestCase
{
    protected FakeSubmitter $fake;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fake = IndexNow::fake();
    }

    protected function track(): \EduLazaro\IndexNow\Registration
    {
        return IndexNow::track(Post::class)->url(fn (Post $post) => $post->url());
    }

    public function test_it_submits_on_every_rise(): void
    {
        $this->track()->whenIncrements('views');

        $post = Post::create(['slug' => 'one', 'views' => 0]);
        $this->fake->reset();

        $post->update(['views' => 1]);
        $this->fake->assertSubmitted('https://example.com/blog/one');

        $this->fake->reset();

        // Unlike whenLeft('views', 0), a later rise counts too.
        $post->update(['views' => 2]);
        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_it_ignores_a_fall_and_a_value_that_stays_put(): void
    {
        $this->track()->whenIncrements('views');

        $post = Post::create(['slug' => 'two', 'views' => 10]);
        $this->fake->reset();

        $post->update(['views' => 4]);
        $this->fake->assertNothingSubmitted();

        $post->update(['slug' => 'two-edited']);
        $this->fake->assertNothingSubmitted();
    }

    public function test_it_combines_with_other_conditions(): void
    {
        $this->track()->whenIncrements('views')->whenHolds('published', true);

        $post = Post::create(['slug' => 'three', 'published' => false, 'views' => 0]);
        $this->fake->reset();

        $post->update(['views' => 5]);
        $this->fake->assertNothingSubmitted();

        $post->update(['published' => true]);
        $this->fake->assertNothingSubmitted();

        $post->update(['views' => 6]);
        $this->fake->assertSubmitted('https://example.com/blog/three');
    }

    public function test_a_record_created_with_a_count_reads_as_a_rise(): void
    {
        // Consistent with whenBecame, which also fires on a create: there is no
        // previous state, so the value did move from nothing to what it holds.
        // A record born with a count is a new page worth submitting.
        $this->track()->whenIncrements('views');

        Post::create(['slug' => 'four', 'views' => 40]);

        $this->fake->assertSubmitted('https://example.com/blog/four');
    }

    public function test_a_record_created_at_zero_does_not(): void
    {
        $this->track()->whenIncrements('views');

        Post::create(['slug' => 'five', 'views' => 0]);

        $this->fake->assertNothingSubmitted();
    }

}
