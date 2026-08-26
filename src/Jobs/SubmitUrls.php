<?php

namespace EduLazaro\IndexNow\Jobs;

use EduLazaro\IndexNow\Exceptions\RetryableSubmissionException;
use EduLazaro\IndexNow\IndexNowManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * One request worth of URLs. The payload travels with the job, so a retry
 * resends exactly what failed instead of re-reading a buffer that has since
 * been emptied.
 */
class SubmitUrls implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public bool $afterCommit = true;

    /**
     * Create the job for one host batch.
     *
     * @param string $host
     * @param list<string> $urls
     * @return void
     */
    public function __construct(
        public readonly string $host,
        public readonly array $urls,
    ) {
    }

    /**
     * How long to wait between attempts, in seconds.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    /**
     * Send this batch, releasing the job when the endpoint rate limits it.
     *
     * @param IndexNowManager $manager
     * @return void
     */
    public function handle(IndexNowManager $manager): void
    {
        try {
            $manager->sendBatch($this->host, $this->urls);
        } catch (RetryableSubmissionException $exception) {
            if ($exception->retryAfter) {
                $this->release($exception->retryAfter);

                return;
            }

            throw $exception;
        }
    }

    /**
     * Identity of this batch, so the same one is not queued twice.
     *
     * @return string
     */
    public function uniqueId(): string
    {
        return $this->host . ':' . sha1(implode('|', $this->urls));
    }
}
