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

    public int $tries = 4;

    /**
     * The waits between attempts, in seconds. Used when the endpoint did not
     * name one of its own. Three entries, so `tries` has to be four: the
     * fourth attempt is the one that gives up.
     *
     * @var list<int>
     */
    protected const BACKOFF = [60, 300, 900];

    /**
     * Create the job, held back until the surrounding transaction commits so a
     * rolled back write is never announced to a search engine.
     *
     * @param string $host The host every URL in this batch belongs to.
     * @param list<string> $urls
     * @return void
     */
    public function __construct(
        public readonly string $host,
        public readonly array $urls,
    ) {
        $this->afterCommit();
    }

    /**
     * Send the batch.
     *
     * Only a retryable failure is caught here. Anything else, a rejected key
     * or a malformed URL, is already a recorded failure by the time it comes
     * back and retrying it would only repeat the rejection.
     *
     * @param IndexNowManager $manager
     * @return void
     */
    public function handle(IndexNowManager $manager): void
    {
        try {
            $manager->sendBatch($this->host, $this->urls);
        } catch (RetryableSubmissionException $exception) {
            // The last attempt rethrows rather than releasing, so the job lands
            // in failed_jobs with the reason it actually failed for instead of
            // a MaxAttemptsExceededException that names nothing.
            if ($this->attempts() >= $this->tries) {
                throw $exception;
            }

            $this->release($exception->retryAfter ?? $this->nextDelay());
        }
    }

    /**
     * The waits the queue applies when the job is released by the framework.
     *
     * Public and array shaped because this is a reserved Laravel hook: the
     * queue calls it while building the payload, from outside the class, and
     * reads the whole schedule at once rather than one attempt at a time.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return self::BACKOFF;
    }

    /**
     * How long to wait before the next attempt, when the endpoint did not say.
     *
     * @return int
     */
    protected function nextDelay(): int
    {
        $attempt = max(1, $this->attempts());

        return self::BACKOFF[$attempt - 1] ?? self::BACKOFF[count(self::BACKOFF) - 1];
    }
}
