<?php

namespace EduLazaro\IndexNow\Events;

use EduLazaro\IndexNow\SubmissionResult;
use Throwable;

class SubmissionFailed
{
    public function __construct(
        public readonly SubmissionResult $result,
        public readonly ?Throwable $exception = null,
    ) {
    }
}
