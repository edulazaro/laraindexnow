<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use EduLazaro\IndexNow\Facades\IndexNow;
use EduLazaro\IndexNow\Submitters\FakeSubmitter;
use EduLazaro\IndexNow\Tests\Fixtures\Post;
use EduLazaro\IndexNow\Tests\TestCase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\URL;

/**
 * Registrations that name a route instead of building the URL themselves.
 *
 * The interesting case is a record that cannot fill the route in: the slug
 * arrives during the same write that publishes it, so the state the record held
 * before that write has no URL at all. Resolving it must not cost the caller
 * their save.
 */
class RouteUrlTest extends TestCase
{
    protected FakeSubmitter $fake;

    protected function defineRoutes($router): void
    {
        /** @var Router $router */
        $router->get('/blog/{slug}', fn () => '')->name('posts.show');
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Testbench serves from localhost, and a host the key does not cover is
        // dropped before it reaches the submitter.
        URL::forceScheme('https');
        URL::forceRootUrl('https://example.com');

        IndexNow::track(Post::class)
            ->url('posts.show')
            ->when('published');

        $this->fake = IndexNow::fake();
    }

    public function test_a_route_name_resolves_against_the_record(): void
    {
        Post::create(['slug' => 'one', 'published' => true]);

        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_a_record_without_a_route_key_submits_nothing_instead_of_throwing(): void
    {
        Post::create(['slug' => null, 'published' => true]);

        $this->fake->assertNothingSubmitted();
    }

    public function test_gaining_a_slug_submits_the_new_url_and_survives_the_missing_old_one(): void
    {
        $post = Post::create(['slug' => null, 'published' => false]);

        $post->update(['slug' => 'one', 'published' => true]);

        $this->fake->assertSubmitted('https://example.com/blog/one');
    }

    public function test_a_renamed_slug_still_submits_both_urls(): void
    {
        $post = Post::create(['slug' => 'one', 'published' => true]);
        $this->fake->reset();

        $post->update(['slug' => 'two']);

        $this->fake->assertSubmitted('https://example.com/blog/two');
        $this->fake->assertSubmitted('https://example.com/blog/one');
    }
}
