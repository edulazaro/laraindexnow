<?php

namespace EduLazaro\IndexNow\Tests\Feature;

use EduLazaro\IndexNow\Contracts\Submitter;
use EduLazaro\IndexNow\Exceptions\RetryableSubmissionException;
use EduLazaro\IndexNow\Facades\IndexNow;
use EduLazaro\IndexNow\IndexNowManager;
use EduLazaro\IndexNow\Jobs\SubmitUrls;
use EduLazaro\IndexNow\SubmissionResult;
use EduLazaro\IndexNow\Tests\Fixtures\Post;
use EduLazaro\IndexNow\Tests\TestCase;
use Illuminate\Contracts\Queue\Job as QueueJobContract;
use Illuminate\Support\Facades\Queue;

/**
 * The queued path, which is the one a production application actually takes.
 *
 * Everything else in this suite runs with `queue.enabled` false, so the job
 * itself was never executed by a test. It shipped without a `handle()` and
 * every submission died in the worker with "Call to undefined method
 * SubmitUrls::__invoke()", which is what Laravel falls back to when a job has
 * no handler.
 */
class QueuedSubmissionTest extends TestCase
{
    public function test_a_write_dispatches_the_flush_job_when_the_queue_is_enabled(): void
    {
        config()->set('indexnow.queue.enabled', true);

        IndexNow::track(Post::class)->url(fn (Post $post) => $post->url())->when('published');

        Queue::fake();

        Post::create(['slug' => 'one', 'published' => true]);

        Queue::assertPushed(\EduLazaro\IndexNow\Jobs\FlushBuffer::class);
    }

    public function test_the_job_submits_its_batch(): void
    {
        $fake = IndexNow::fake();

        (new SubmitUrls('example.com', ['https://example.com/one']))
            ->handle(app(IndexNowManager::class));

        $fake->assertSubmitted('https://example.com/one');
    }

    public function test_a_retryable_failure_is_released_with_the_endpoints_retry_after(): void
    {
        $this->bindFailingSubmitter(retryAfter: 42);

        $queueJob = $this->fakeQueueJob(attempts: 1);
        $queueJob->expects($this->once())->method('release')->with(42);

        $job = new SubmitUrls('example.com', ['https://example.com/one']);
        $job->setJob($queueJob);

        $job->handle(app(IndexNowManager::class));
    }

    public function test_a_retryable_failure_without_a_retry_after_backs_off(): void
    {
        $this->bindFailingSubmitter();

        foreach ([1 => 60, 2 => 300, 3 => 900] as $attempt => $expected) {
            $queueJob = $this->fakeQueueJob($attempt);
            $queueJob->expects($this->once())->method('release')->with($expected);

            $job = new SubmitUrls('example.com', ['https://example.com/one']);
            $job->setJob($queueJob);

            $job->handle(app(IndexNowManager::class));
        }
    }

    public function test_the_last_attempt_fails_with_the_real_reason(): void
    {
        $this->bindFailingSubmitter();

        $queueJob = $this->fakeQueueJob(attempts: 4);
        $queueJob->expects($this->never())->method('release');

        $job = new SubmitUrls('example.com', ['https://example.com/one']);
        $job->setJob($queueJob);

        $this->expectException(RetryableSubmissionException::class);

        $job->handle(app(IndexNowManager::class));
    }

    /**
     * A submitter that always raises a retryable failure.
     */
    protected function bindFailingSubmitter(?int $retryAfter = null): void
    {
        $this->app->instance(Submitter::class, new class ($retryAfter) implements Submitter {
            public function __construct(private ?int $retryAfter)
            {
            }

            public function submit(string $host, array $urls): SubmissionResult
            {
                throw new RetryableSubmissionException('The endpoint answered 503.', $host, $urls, $this->retryAfter);
            }
        });
    }

    /**
     * A queue job double that records the delay it was released with.
     *
     * A PHPUnit mock rather than a hand written class: the Job contract has
     * twenty methods and a signature drifting out of step with the installed
     * Laravel is a fatal error, not a failed assertion.
     */
    protected function fakeQueueJob(int $attempts): object
    {
        $job = $this->createMock(QueueJobContract::class);
        $job->method('attempts')->willReturn($attempts);

        return $job;
    }
}
