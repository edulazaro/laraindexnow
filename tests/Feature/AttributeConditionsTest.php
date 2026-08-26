<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use EduLazaro\IndexNow\Facades\IndexNow;
use EduLazaro\IndexNow\Submitters\FakeSubmitter;
use EduLazaro\IndexNow\Tests\Fixtures\Post;
use EduLazaro\IndexNow\Tests\TestCase;
use InvalidArgumentException;

class AttributeConditionsTest extends TestCase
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

    public function test_an_attribute_on_its_own_is_a_truth_test(): void
    {
        $this->track()->whenChanged('slug')->when('published');

        $yes = Post::create(['slug' => 'yes', 'published' => true]);
        $no = Post::create(['slug' => 'no', 'published' => false]);
        $this->fake->reset();

        $no->update(['slug' => 'no-2']);
        $this->fake->assertNothingSubmitted();

        $yes->update(['slug' => 'yes-2']);
        $this->fake->assertSubmitted('https://example.com/blog/yes-2');
    }

    public function test_whenNot_is_the_opposite(): void
    {
        $this->track()->whenChanged('slug')->whenNot('published');

        $post = Post::create(['slug' => 'draft', 'published' => false]);
        $this->fake->reset();

        $post->update(['slug' => 'draft-2']);
        $this->fake->assertSubmitted('https://example.com/blog/draft-2');

        $this->fake->reset();

        $post->update(['published' => true]);
        $this->fake->reset();
        $post->update(['slug' => 'draft-3']);
        $this->fake->assertNothingSubmitted();
    }

    public function test_a_zero_count_is_not_true(): void
    {
        // A counter read back from the database is 0, and "0" on some drivers.
        $this->track()->whenChanged('slug')->when('views');

        $post = Post::create(['slug' => 'empty', 'views' => 0]);
        $this->fake->reset();

        $post = Post::where('slug', 'empty')->first();
        $post->update(['slug' => 'empty-2']);
        $this->fake->assertNothingSubmitted();

        $post->update(['views' => 1]);
        $this->fake->reset();
        $post->update(['slug' => 'empty-3']);
        $this->fake->assertSubmitted('https://example.com/blog/empty-3');
    }

    public function test_it_compares_with_an_operator(): void
    {
        $this->track()->whenChanged('slug')->when('views', '>', 10);

        $post = Post::create(['slug' => 'few', 'views' => 10]);
        $this->fake->reset();

        $post->update(['slug' => 'few-2']);
        $this->fake->assertNothingSubmitted();

        $post->update(['views' => 11]);
        $this->fake->reset();
        $post->update(['slug' => 'few-3']);
        $this->fake->assertSubmitted('https://example.com/blog/few-3');
    }

    public function test_numbers_are_compared_as_numbers(): void
    {
        // Lexically "9" is greater than "10", which is the trap here.
        $this->track()->whenChanged('slug')->when('views', '>=', 10);

        $post = Post::create(['slug' => 'nine', 'views' => 9]);
        $this->fake->reset();

        $post = Post::where('slug', 'nine')->first();
        $post->update(['slug' => 'nine-2']);
        $this->fake->assertNothingSubmitted();
    }

    public function test_every_operator(): void
    {
        $cases = [
            ['=', 5, true], ['==', 5, true], ['=', 4, false],
            ['!=', 4, true], ['<>', 5, false],
            ['>', 4, true], ['>', 5, false],
            ['>=', 5, true], ['<', 6, true], ['<=', 5, true], ['<=', 4, false],
        ];

        foreach ($cases as [$operator, $value, $expected]) {
            $registration = IndexNow::track(Post::class)->url(fn (Post $p) => $p->url())
                ->whenChanged('slug')->when('views', $operator, $value);

            $post = new Post(['slug' => 'x', 'views' => 5]);

            $this->assertSame(
                $expected,
                $registration->passes($post),
                sprintf('5 %s %s', $operator, var_export($value, true)),
            );
        }
    }

    public function test_an_unknown_operator_is_refused_when_it_is_declared(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->track()->when('views', '=>', 1);
    }

    public function test_ordering_against_null_is_never_true(): void
    {
        $this->track()->whenChanged('slug')->when('review', '>', 'a');

        $post = Post::create(['slug' => 'null-review', 'review' => null]);
        $this->fake->reset();

        $post->update(['slug' => 'null-review-2']);
        $this->fake->assertNothingSubmitted();
    }

    public function test_these_conditions_do_not_turn_a_registration_into_a_transition_rule(): void
    {
        // Backfill has to be able to answer them, so they are state, not change.
        $registration = $this->track()->when('published')->whenNot('review')->when('views', '>', 0);

        $this->assertFalse($registration->hasTransitions());
        $this->assertTrue($registration->passes(new Post(['published' => true, 'views' => 3])));
        $this->assertFalse($registration->passes(new Post(['published' => true, 'views' => 0])));
    }
}
