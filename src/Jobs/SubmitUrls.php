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

}
