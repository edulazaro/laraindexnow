<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use EduLazaro\IndexNow\Facades\IndexNow;
use EduLazaro\IndexNow\Submitters\FakeSubmitter;
use EduLazaro\IndexNow\Tests\Fixtures\Post;
use EduLazaro\IndexNow\Tests\TestCase;

class MultipleRegistrationsTest extends TestCase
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

    public function test_track_opens_a_new_registration_every_time(): void
    {
        $first = $this->track();
        $second = $this->track();

        $this->assertNotSame($first, $second);
        $this->assertCount(2, IndexNow::registrationsFor(Post::class));
        $this->assertSame($first, IndexNow::registrationFor(Post::class));
    }

    public function test_registrations_combine_with_or(): void
    {
        // Two routes to the same page being worth indexing: it gets published
        // with views already on it, or it gains views while already published.
        $this->track()->whenBecame('published', true)->when(fn (Post $p) => $p->views > 0);
        $this->track()->whenLeft('views', 0)->whenHolds('published', true);

        $post = Post::create(['slug' => 'one', 'published' => false, 'views' => 0]);
        $this->fake->assertNothingSubmitted();

        // Publishing with no views satisfies neither: the first wants views,
        // the second wants views to move.
        $post->update(['published' => true]);
        $this->fake->assertNothingSubmitted();

        // The second registration alone carries this one.
        $post->update(['views' => 3]);
        $this->fake->assertSubmitted('https://example.com/blog/one');

        $this->fake->reset();

        // Neither wants a later rise: views left zero once and only once.
        $post->update(['views' => 4]);
        $this->fake->assertNothingSubmitted();
    }

    public function test_the_other_route_carries_it_on_its_own(): void
    {
        $this->track()->whenBecame('published', true)->when(fn (Post $p) => $p->views > 0);
        $this->track()->whenLeft('views', 0)->whenHolds('published', true);

        // Views arrive first, while unpublished, so the second registration
        // cannot fire. Publishing later is what makes the page indexable.
        $post = Post::create(['slug' => 'two', 'published' => false, 'views' => 0]);
        $post->update(['views' => 9]);
        $this->fake->assertNothingSubmitted();

        $post->update(['published' => true]);
        $this->fake->assertSubmitted('https://example.com/blog/two');
    }

    public function test_a_url_is_submitted_once_when_both_registrations_match(): void
    {
        $this->track()->whenBecame('published', true);
        $this->track()->whenChanged('published');

        $post = Post::create(['slug' => 'three', 'published' => false]);
        $post->update(['published' => true]);

        $this->fake->assertSubmittedCount(1);
        $this->fake->assertSubmitted('https://example.com/blog/three');
    }

    public function test_each_registration_keeps_its_own_ignored_attributes(): void
    {
        // Predicates, so both fall back to the indexable comparison and the
        // ignore lists are the only thing telling them apart.
        $this->track()->when('published', true)->ignoring(['review']);
        $this->track()->when('published', true)->ignoring(['slug']);

        $post = Post::create(['slug' => 'four', 'published' => true]);
        $this->fake->reset();

        // Ignored by the first registration but not by the second.
        $post->update(['review' => 'correct']);
        $this->fake->assertSubmitted('https://example.com/blog/four');
    }
}
