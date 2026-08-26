<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use EduLazaro\IndexNow\Facades\IndexNow;
use EduLazaro\IndexNow\Submitters\FakeSubmitter;
use EduLazaro\IndexNow\Tests\Fixtures\Post;
use EduLazaro\IndexNow\Tests\TestCase;

/**
 * A boolean column with no `boolean` cast on the model: what the database hands
 * back is 1, what PHP just assigned is true, and a condition has to read both
 * the same way. Post deliberately casts nothing, which is the common case.
 */
class BooleanColumnTest extends TestCase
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

    public function test_whenHolds_reads_a_record_the_same_however_it_reached_memory(): void
    {
        $this->track()->whenChanged('slug')->whenHolds('published', true);

        Post::create(['slug' => 'assigned', 'published' => true]);
        Post::create(['slug' => 'hydrated', 'published' => true]);
        $this->fake->reset();

        // Assigned in PHP: the attribute is a real boolean.
        $assigned = Post::where('slug', 'assigned')->first();
        $assigned->published = true;
        $assigned->update(['slug' => 'assigned-2']);
        $this->fake->assertSubmitted('https://example.com/blog/assigned-2');

        $this->fake->reset();

        // Read back from the database: the very same value arrives as 1.
        $hydrated = Post::where('slug', 'hydrated')->first();
        $this->assertIsInt($hydrated->published);
        $hydrated->update(['slug' => 'hydrated-2']);
        $this->fake->assertSubmitted('https://example.com/blog/hydrated-2');
    }

    public function test_a_transition_to_true_is_seen_on_a_hydrated_record(): void
    {
        $this->track()->whenBecame('published', true);

        Post::create(['slug' => 'one', 'published' => false]);
        $this->fake->reset();

        $post = Post::where('slug', 'one')->first();
        $post->update(['published' => true]);
        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_leaving_a_false_column_is_seen_on_a_hydrated_record(): void
    {
        $this->track()->whenLeft('published', false);

        Post::create(['slug' => 'two', 'published' => false]);
        $this->fake->reset();

        $post = Post::where('slug', 'two')->first();
        $post->update(['published' => true]);
        $this->fake->assertSubmitted('https://example.com/blog/two');
    }

    public function test_false_still_means_false(): void
    {
        $this->track()->whenChanged('slug')->whenHolds('published', true);

        Post::create(['slug' => 'three', 'published' => false]);
        $this->fake->reset();

        $post = Post::where('slug', 'three')->first();
        $post->update(['slug' => 'three-2']);
        $this->fake->assertNothingSubmitted();
    }

    public function test_assigning_the_same_value_in_another_shape_is_not_a_change(): void
    {
        // 1 in the database, true assigned over it: nothing actually changed,
        // and a condition on the change should not fire.
        $this->track()->whenChanged('published');

        Post::create(['slug' => 'four', 'published' => true]);
        $this->fake->reset();

        $post = Post::where('slug', 'four')->first();
        $post->published = true;
        $post->update(['slug' => 'four-2']);
        $this->fake->assertNothingSubmitted();
    }

    public function test_a_string_is_not_coerced_into_a_boolean(): void
    {
        // review holds 'correct', which is truthy in PHP but is not a boolean.
        $this->track()->whenChanged('slug')->whenHolds('review', true);

        Post::create(['slug' => 'five', 'review' => 'correct']);
        $this->fake->reset();

        $post = Post::where('slug', 'five')->first();
        $post->update(['slug' => 'five-2']);
        $this->fake->assertNothingSubmitted();
    }
}
