<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use EduLazaro\IndexNow\Contracts\Submitter;
use EduLazaro\IndexNow\Facades\IndexNow;
use EduLazaro\IndexNow\KeyRepository;
use EduLazaro\IndexNow\Jobs\FlushBuffer;
use EduLazaro\IndexNow\Tests\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class SubmissionTest extends TestCase
{
    public function test_a_single_url_goes_out_as_a_get(): void
    {
        Http::fake([
            'api.indexnow.org/*' => Http::response('', 200),
        ]);

        $results = IndexNow::submitNow('https://example.com/one');

        $this->assertTrue($results[0]->successful);

        Http::assertSent(function ($request) {
            return $request->method() === 'GET'
                && str_contains($request->url(), 'url=' . urlencode('https://example.com/one'))
                && str_contains($request->url(), 'key=testkey0123456789abcdef');
        });
    }

    public function test_several_urls_go_out_as_one_post(): void
    {
        Http::fake([
            'api.indexnow.org/*' => Http::response('', 200),
        ]);

        IndexNow::submitNow(['https://example.com/one', 'https://example.com/two']);

        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && $request['host'] === 'example.com'
                && $request['urlList'] === ['https://example.com/one', 'https://example.com/two'];
        });
    }

    public function test_urls_are_grouped_per_host(): void
    {
        config()->set('indexnow.keys', ['example.com' => 'one12345', 'example.org' => 'two12345']);
        config()->set('indexnow.key', null);

        // Both are singletons that read the config when first resolved, so the
        // new keys only take effect once they are rebuilt. Refreshing the whole
        // application would re-run defineEnvironment and undo the config above.
        $this->app->forgetInstance(KeyRepository::class);
        $this->app->forgetInstance(Submitter::class);

        Http::fake(['api.indexnow.org/*' => Http::response('', 200)]);

        IndexNow::submitNow([
            'https://example.com/a',
            'https://example.com/b',
            'https://example.org/c',
        ]);

        Http::assertSentCount(2);
    }

    public function test_a_202_is_a_success_not_a_failure(): void
    {
        Http::fake(['api.indexnow.org/*' => Http::response('', 202)]);

        $results = IndexNow::submitNow('https://example.com/one');

        $this->assertTrue($results[0]->successful);
        $this->assertStringContainsString('verified', $results[0]->message);
    }

    public function test_a_403_explains_the_key_file(): void
    {
        Http::fake(['api.indexnow.org/*' => Http::response('', 403)]);

        $results = IndexNow::submitNow('https://example.com/one');

        $this->assertFalse($results[0]->successful);
        $this->assertStringContainsString('.txt', $results[0]->message);
    }

    public function test_a_429_is_retryable(): void
    {
        Http::fake(['api.indexnow.org/*' => Http::response('', 429)]);

        $this->expectException(\EduLazaro\IndexNow\Exceptions\RetryableSubmissionException::class);

        IndexNow::submitNow('https://example.com/one');
    }

    public function test_nothing_is_submitted_outside_the_allowed_environments(): void
    {
        config()->set('indexnow.environments', ['production']);
        $this->app['env'] = 'local';

        $this->assertFalse(IndexNow::enabled());
        $this->assertSame([], IndexNow::submitNow('https://example.com/one'));
    }

    public function test_queued_submissions_are_buffered_behind_one_flush_job(): void
    {
        config()->set('indexnow.queue.enabled', true);
        Queue::fake();

        IndexNow::submit('https://example.com/one');
        IndexNow::submit('https://example.com/two');
        IndexNow::submit('https://example.com/three');

        $this->assertSame(3, IndexNow::buffer()->count());

        Queue::assertPushed(FlushBuffer::class, 1);
    }

    public function test_the_key_file_is_served_for_the_current_host(): void
    {
        $this->get('https://example.com/testkey0123456789abcdef.txt')
            ->assertOk()
            ->assertSee('testkey0123456789abcdef')
            ->assertHeader('Content-Type', 'text/plain; charset=utf-8');
    }

    public function test_the_wrong_key_is_a_404(): void
    {
        $this->get('https://example.com/wrongkey0123456789.txt')->assertNotFound();
    }
}
