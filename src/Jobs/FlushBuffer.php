<?php

namespace EduLazaro\IndexNow\Jobs;

use EduLazaro\IndexNow\IndexNowManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Drains the buffer and hands each host batch to its own job. Cheap and
 * idempotent: draining an empty buffer does nothing.
 */
class FlushBuffer implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    /**
     * Create the job, held back until the surrounding transaction commits so a
     * rolled back write is never announced to a search engine.
     *
     * @return void
     */
    public function __construct()
    {
        $this->afterCommit();
    }

    /**
     * Drain the buffer into one job per host batch.
     *
     * @param IndexNowManager $manager
     * @return void
     */
    public function handle(IndexNowManager $manager): void
    {
        $this->releaseMarker();

        $manager->flush();
    }

    /**
     * Released before draining, so events arriving while this job runs can
     * schedule the next flush instead of being held until the window expires.
     *
     * @return void
     */
    protected function releaseMarker(): void
    {
        $key = config('indexnow.buffer.key', 'indexnow:buffer') . ':scheduled';

        Cache::store(config('indexnow.buffer.store'))->forget($key);
    }
}
