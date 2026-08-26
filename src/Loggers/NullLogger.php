<?php

namespace EduLazaro\IndexNow\Loggers;

use EduLazaro\IndexNow\Contracts\SubmissionLogger;
use EduLazaro\IndexNow\SubmissionResult;

class NullLogger implements SubmissionLogger
{
    /**
     * Discard the outcome.
     *
     * @param SubmissionResult $result
     * @return void
     */
    public function record(SubmissionResult $result): void
    {
    }
}
