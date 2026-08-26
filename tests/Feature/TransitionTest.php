<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use EduLazaro\IndexNow\Facades\IndexNow;
use EduLazaro\IndexNow\Submitters\FakeSubmitter;
use EduLazaro\IndexNow\Tests\Fixtures\Post;
use EduLazaro\IndexNow\Tests\TestCase;

class TransitionTest extends TestCase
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

    public function test_it_submits_only_on_the_transition_to_a_value(): void
    {
        $this->track()->whenBecame('status', 'published');

        $post = Post::create(['slug' => 'one', 'status' => 'draft']);
        $this->fake->assertNothingSubmitted();

        $post->update(['status' => 'published']);
        $this->fake->assertSubmitted('https://example.com/blog/one');

        $this->fake->reset();

        // Still published, so it did not become published again.
        $post->update(['slug' => 'one-edited']);
        $this->fake->assertNothingSubmitted();
    }

    public function test_conditions_combine_with_and(): void
    {
        $this->track()
            ->whenBecame('published', true)
            ->when('review', 'correct');

        $post = Post::create(['slug' => 'one', 'published' => false, 'review' => 'pending']);

        // The transition happens but the other attribute does not hold.
        $post->update(['published' => true]);
        $this->fake->assertNothingSubmitted();

        // The other attribute holds but there is no transition any more.
        $post->update(['review' => 'correct']);
        $this->fake->assertNothingSubmitted();

        $post->update(['published' => false]);
        $post->update(['published' => true]);
        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_a_map_declares_several_conditions_at_once(): void
    {
        $this->track()->when(['status' => 'published', 'review' => 'correct']);

        Post::create(['slug' => 'one', 'status' => 'published', 'review' => 'pending']);
        $this->fake->assertNothingSubmitted();

        Post::create(['slug' => 'two', 'status' => 'published', 'review' => 'correct']);
        $this->fake->assertSubmitted('https://example.com/blog/two');
    }

    public function test_a_map_works_for_transitions_too(): void
    {
        $this->track()->whenBecame(['published' => true, 'status' => 'live']);

        $post = Post::create(['slug' => 'one', 'published' => false, 'status' => 'draft']);

        $post->update(['published' => true]);
        $this->fake->assertNothingSubmitted();

        $post->update(['published' => false, 'status' => 'draft']);
        $post->update(['published' => true, 'status' => 'live']);
        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_a_value_may_be_any_of_several(): void
    {
        $this->track()->whenBecameIn('status', ['published', 'featured']);

        $post = Post::create(['slug' => 'one', 'status' => 'draft']);
        $post->update(['status' => 'featured']);

        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_it_pins_down_both_ends_of_a_transition(): void
    {
        $this->track()->whenBecameFrom('status', 'published', 'draft');

        $post = Post::create(['slug' => 'one', 'status' => 'review']);

        $post->update(['status' => 'published']);
        $this->fake->assertNothingSubmitted();

        $post->update(['status' => 'draft']);
        $post->update(['status' => 'published']);
        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_it_submits_when_a_value_is_left_behind(): void
    {
        $this->track()->whenLeft('status', 'published');

        $post = Post::create(['slug' => 'one', 'status' => 'published']);
        $this->fake->assertNothingSubmitted();

        $post->update(['status' => 'draft']);
        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_it_submits_on_a_bare_change(): void
    {
        $this->track()->whenChanged('slug', 'status');

        $post = Post::create(['slug' => 'one', 'status' => 'draft']);
        $this->fake->reset();

        $post->update(['views' => 5]);
        $this->fake->assertNothingSubmitted();

        $post->update(['slug' => 'two']);
        $this->fake->assertSubmitted('https://example.com/blog/two');
    }

    public function test_it_can_require_the_previous_value(): void
    {
        $this->track()->whenWas('review', 'pending')->whenChanged('review');

        $post = Post::create(['slug' => 'one', 'review' => 'pending']);

        $post->update(['review' => 'correct']);
        $this->fake->assertSubmitted('https://example.com/blog/one');

        $this->fake->reset();

        $post->update(['review' => 'rejected']);
        $this->fake->assertNothingSubmitted();
    }

    public function test_a_boolean_transition_reads_naturally(): void
    {
        $this->track()->whenBecame('published', true);

        $post = Post::create(['slug' => 'one', 'published' => false]);
        $this->fake->assertNothingSubmitted();

        $post->update(['published' => true]);
        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_state_conditions_alone_keep_the_enter_and_leave_behaviour(): void
    {
        $this->track()->when('status', 'published');

        $post = Post::create(['slug' => 'one', 'status' => 'published']);
        $this->fake->assertSubmitted('https://example.com/blog/one');

        $this->fake->reset();

        // Leaving the index still submits, so the engines recrawl and drop it.
        $post->update(['status' => 'draft']);
        $this->fake->assertSubmitted('https://example.com/blog/one');
    }
}
