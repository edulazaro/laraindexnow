<?php

namespace EduLazaro\IndexNow\Events;

use EduLazaro\IndexNow\SubmissionResult;
use Throwable;

class SubmissionFailed
{
    /**
     * Create the event.
     *
     * @param SubmissionResult $result
     * @param Throwable|null $exception
     * @return void
     */
    public function __construct(
        public readonly SubmissionResult $result,
        public readonly ?Throwable $exception = null,
    ) {
    }
}
