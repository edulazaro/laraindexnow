<?php

namespace EduLazaro\IndexNow\Loggers;

use EduLazaro\IndexNow\Contracts\SubmissionLogger;
use EduLazaro\IndexNow\SubmissionResult;

class NullLogger implements SubmissionLogger
{
    public function record(SubmissionResult $result): void
    {
    }
}
