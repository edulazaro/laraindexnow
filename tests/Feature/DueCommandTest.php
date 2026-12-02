<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use Carbon\CarbonImmutable;
use EduLazaro\IndexNow\Contracts\Source;
use EduLazaro\IndexNow\Contracts\Submitter;
use EduLazaro\IndexNow\Facades\IndexNow;
use EduLazaro\IndexNow\KeyRepository;
use EduLazaro\IndexNow\Page;
use EduLazaro\IndexNow\Support\Dedupe;
use EduLazaro\IndexNow\Tests\DueTestCase;
use EduLazaro\IndexNow\Tests\Fixtures\ScheduledPost;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class DueCommandTest extends DueTestCase
{
    /**
     * @param array<string, string> $pages url => change date
     * @return Source
     */
    protected function source(array $pages): Source
    {
        return new class($pages) implements Source {
            public function __construct(protected array $pages)
            {
            }

            public function changedSince(CarbonImmutable $since): iterable
            {
                foreach ($this->pages as $url => $changed) {
                    $date = new CarbonImmutable($changed, 'UTC');

                    if ($date >= $since) {
                        yield new Page($url, $date);
                    }
                }
            }
        };
    }

    protected function useRealTransport(): void
    {
        $this->app->forgetInstance(Submitter::class);
    }

    public function test_a_scheduled_post_is_sent_once_its_date_passes(): void
    {
        $fake = IndexNow::fake();

        IndexNow::track(ScheduledPost::class)
            ->url(fn (ScheduledPost $post) => $post->url())
            ->when('status', 'published')
            ->publishesAt('published_at')
            ->changesAt('content_updated_at');

        IndexNow::withoutSubmissions(fn () => ScheduledPost::create([
            'slug' => 'launch', 'status' => 'published', 'published_at' => '2026-12-02 18:00:00',
        ]));

        // Not public yet: nothing to announce.
        $this->artisan('indexnow:due')->expectsOutputToContain('Nothing to announce')->assertSuccessful();
        $fake->assertNothingSubmitted();

        // The date passes. No write happens, so no event ever fires.
        $this->at('2026-12-02 18:30:00');

        $this->artisan('indexnow:due')->assertSuccessful();
        $fake->assertSubmittedCount(1);
        $fake->assertSubmitted('https://example.com/blog/launch');
    }

    public function test_a_post_whose_date_has_not_come_is_not_submitted_on_save(): void
    {
        $fake = IndexNow::fake();

        IndexNow::track(ScheduledPost::class)
            ->url(fn (ScheduledPost $post) => $post->url())
            ->when('status', 'published')
            ->publishesAt('published_at');

        $later = ScheduledPost::create(['slug' => 'later', 'status' => 'published', 'published_at' => '2026-12-02 18:00:00']);
        ScheduledPost::create(['slug' => 'undated', 'status' => 'published']);

        $fake->assertNothingSubmitted();

        // Moving the date into the past by hand is entering the index.
        $later->update(['published_at' => '2026-12-02 11:00:00']);

        $fake->assertSubmittedCount(1);
        $fake->assertSubmitted('https://example.com/blog/later');
    }

    public function test_sync_leaves_out_posts_whose_date_has_not_come(): void
    {
        $fake = IndexNow::fake();

        IndexNow::track(ScheduledPost::class)
            ->url(fn (ScheduledPost $post) => $post->url())
            ->when('status', 'published')
            ->publishesAt('published_at');

        IndexNow::withoutSubmissions(function () {
            ScheduledPost::create(['slug' => 'live', 'status' => 'published', 'published_at' => '2026-11-20 09:00:00']);
            ScheduledPost::create(['slug' => 'later', 'status' => 'published', 'published_at' => '2026-12-02 18:00:00']);
            ScheduledPost::create(['slug' => 'undated', 'status' => 'published']);
        });

        $this->artisan('indexnow:sync ScheduledPost')->assertSuccessful();

        $fake->assertSubmitted('https://example.com/blog/live');
        $fake->assertNotSubmitted('https://example.com/blog/later');
        $fake->assertNotSubmitted('https://example.com/blog/undated');
    }

    public function test_an_edit_made_through_the_query_builder_is_announced(): void
    {
        $fake = IndexNow::fake();

        IndexNow::track(ScheduledPost::class)
            ->url(fn (ScheduledPost $post) => $post->url())
            ->publishesAt('published_at')
            ->changesAt('content_updated_at');

        IndexNow::withoutSubmissions(fn () => ScheduledPost::create(['slug' => 'old', 'published_at' => '2026-11-01 09:00:00']));

        $this->artisan('indexnow:due')->assertSuccessful();
        $fake->assertNothingSubmitted();

        ScheduledPost::query()->update(['content_updated_at' => '2026-12-02 08:00:00']);

        $this->artisan('indexnow:due')->assertSuccessful();
        $fake->assertSubmitted('https://example.com/blog/old');
    }

    public function test_conditions_of_the_registration_keep_records_out(): void
    {
        $fake = IndexNow::fake();

        IndexNow::track(ScheduledPost::class)
            ->url(fn (ScheduledPost $post) => $post->url())
            ->when('status', 'published')
            ->publishesAt('published_at');

        IndexNow::withoutSubmissions(function () {
            ScheduledPost::create(['slug' => 'in', 'status' => 'published', 'published_at' => '2026-12-02 06:00:00']);
            ScheduledPost::create(['slug' => 'out', 'status' => 'draft', 'published_at' => '2026-12-02 06:00:00']);
        });

        $this->artisan('indexnow:due')->assertSuccessful();

        $fake->assertSubmitted('https://example.com/blog/in');
        $fake->assertNotSubmitted('https://example.com/blog/out');
    }

    public function test_it_reads_custom_sources_and_submits_a_url_once(): void
    {
        $fake = IndexNow::fake();

        IndexNow::source($this->source(['https://example.com/a' => '2026-12-02 01:00:00']));
        IndexNow::source($this->source(['https://example.com/a' => '2026-12-02 03:00:00', 'https://example.com/b' => '2026-12-02 02:00:00']));

        $this->artisan('indexnow:due')->assertSuccessful();

        $fake->assertSubmittedCount(2);
        $this->assertCount(1, $fake->submissions());
    }

    public function test_a_page_dated_in_the_future_by_a_careless_source_is_not_sent(): void
    {
        $fake = IndexNow::fake();

        IndexNow::source(new class implements Source {
            public function changedSince(CarbonImmutable $since): iterable
            {
                yield new Page('https://example.com/later', new CarbonImmutable('2026-12-09 00:00:00', 'UTC'));
            }
        });

        $this->artisan('indexnow:due')->assertSuccessful();

        $fake->assertNothingSubmitted();
    }

    public function test_the_window_is_the_configured_hours_and_the_option_overrides_it(): void
    {
        $fake = IndexNow::fake();

        IndexNow::source($this->source([
            'https://example.com/last-month' => '2026-11-10 00:00:00',
            'https://example.com/yesterday' => '2026-12-01 18:00:00',
            'https://example.com/an-hour-ago' => '2026-12-02 11:00:00',
        ]));

        // 25 hours by default: yesterday at 18:00 is 18 hours ago.
        $this->artisan('indexnow:due')->assertSuccessful();
        $this->assertEqualsCanonicalizing(['https://example.com/yesterday', 'https://example.com/an-hour-ago'], $fake->submitted());

        $fake->reset();
        $this->artisan('indexnow:due --hours=2')->assertSuccessful();
        $this->assertSame(['https://example.com/an-hour-ago'], $fake->submitted());

        $fake->reset();
        config()->set('indexnow.due.hours', 24 * 30);
        $this->artisan('indexnow:due')->assertSuccessful();
        $this->assertCount(3, $fake->submitted());
    }

    public function test_it_has_no_memory_and_sends_again_on_every_run(): void
    {
        $fake = IndexNow::fake();

        IndexNow::source($this->source(['https://example.com/a' => '2026-12-02 03:00:00']));

        $this->artisan('indexnow:due')->assertSuccessful();
        $this->artisan('indexnow:due')->assertSuccessful();

        $this->assertCount(2, $fake->submissions());
    }

    public function test_the_deduplication_window_still_applies(): void
    {
        $fake = IndexNow::fake();

        config()->set('indexnow.dedupe.enabled', true);
        $this->app->forgetInstance(Dedupe::class);

        IndexNow::source($this->source(['https://example.com/a' => '2026-12-02 03:00:00']));

        $this->artisan('indexnow:due')->assertSuccessful();
        $this->artisan('indexnow:due')->assertSuccessful();

        $this->assertCount(1, $fake->submissions());
    }

    public function test_an_invalid_hours_option_is_an_error(): void
    {
        IndexNow::fake();

        $this->artisan('indexnow:due --hours=0')->expectsOutputToContain('--hours has to be')->assertFailed();
        $this->artisan('indexnow:due --hours=soon')->expectsOutputToContain('--hours has to be')->assertFailed();
    }

    public function test_the_environment_guard_sends_nothing_and_is_not_an_error(): void
    {
        $this->useRealTransport();
        Http::fake();

        IndexNow::source($this->source(['https://example.com/a' => '2026-12-02 03:00:00']));
        config()->set('indexnow.environments', ['staging']);

        $this->artisan('indexnow:due')->expectsOutputToContain('disabled in this environment')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_the_master_switch_sends_nothing(): void
    {
        $this->useRealTransport();
        Http::fake();

        IndexNow::source($this->source(['https://example.com/a' => '2026-12-02 03:00:00']));
        config()->set('indexnow.enabled', false);

        $this->artisan('indexnow:due')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_the_null_driver_is_skipped_and_not_an_error(): void
    {
        config()->set('indexnow.driver', 'null');
        $this->useRealTransport();
        Http::fake();

        IndexNow::source($this->source(['https://example.com/a' => '2026-12-02 03:00:00']));

        $this->artisan('indexnow:due')->expectsOutputToContain('skipped')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_a_rejected_submission_is_a_failure(): void
    {
        $this->useRealTransport();
        Http::fake(['api.indexnow.org/*' => Http::response('', 403)]);

        IndexNow::source($this->source(['https://example.com/a' => '2026-12-02 03:00:00']));

        $this->artisan('indexnow:due')->expectsOutputToContain('failed')->assertFailed();
    }

    public function test_a_retryable_failure_on_one_host_does_not_stop_the_others(): void
    {
        $this->useRealTransport();

        config()->set('indexnow.keys', ['example.com' => 'keyone0123456789', 'example.org' => 'keytwo0123456789']);
        $this->app->forgetInstance(KeyRepository::class);
        $this->useRealTransport();

        Http::fake(fn ($request) => str_contains($request->url(), 'example.com') ? Http::response('', 503) : Http::response('', 200));

        IndexNow::source($this->source(['https://example.com/a' => '2026-12-02 03:00:00', 'https://example.org/a' => '2026-12-02 03:00:00']));

        $this->artisan('indexnow:due')->assertFailed();

        Http::assertSentCount(2);
    }

    public function test_a_success_exits_cleanly(): void
    {
        $this->useRealTransport();
        Http::fake(['api.indexnow.org/*' => Http::response('', 200)]);

        IndexNow::source($this->source(['https://example.com/a' => '2026-12-02 03:00:00']));

        $this->artisan('indexnow:due')->expectsOutputToContain('ok')->assertSuccessful();

        Http::assertSentCount(1);
    }

    public function test_a_dry_run_lists_without_sending(): void
    {
        $fake = IndexNow::fake();

        IndexNow::source($this->source(['https://example.com/a' => '2026-12-02 03:00:00']));

        $this->artisan('indexnow:due --dry-run')
            ->expectsOutputToContain('https://example.com/a')
            ->expectsOutputToContain('dry run')
            ->assertSuccessful();

        $fake->assertNothingSubmitted();
    }

    public function test_a_failing_source_is_reported_and_the_others_still_run(): void
    {
        $fake = IndexNow::fake();

        IndexNow::source(new class implements Source {
            public function changedSince(CarbonImmutable $since): iterable
            {
                throw new RuntimeException('sitemap is down');
            }
        });
        IndexNow::source($this->source(['https://example.com/a' => '2026-12-02 03:00:00']));

        $this->artisan('indexnow:due')->expectsOutputToContain('sitemap is down')->assertFailed();

        $fake->assertSubmitted('https://example.com/a');
    }

    public function test_pages_are_sent_one_request_per_host(): void
    {
        $fake = IndexNow::fake();

        config()->set('indexnow.keys', ['example.com' => 'keyone0123456789', 'example.org' => 'keytwo0123456789']);
        $this->app->forgetInstance(KeyRepository::class);

        IndexNow::source($this->source([
            'https://example.com/a' => '2026-12-02 03:00:00',
            'https://example.org/a' => '2026-12-02 03:00:00',
            'https://example.com/b' => '2026-12-02 03:00:00',
        ]));

        $this->artisan('indexnow:due')->assertSuccessful();

        $counts = [];

        foreach ($fake->submissions() as $result) {
            $counts[$result->host] = $result->count();
        }

        ksort($counts);

        $this->assertSame(['example.com' => 2, 'example.org' => 1], $counts);
    }

    public function test_the_command_is_not_scheduled_by_the_package(): void
    {
        $this->assertSame([], collect($this->app->make(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'indexnow'))
            ->all());
    }
}
