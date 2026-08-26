<?php

namespace EduLazaro\IndexNow\Contracts;

use EduLazaro\IndexNow\SubmissionResult;

interface SubmissionLogger
{
    public function record(SubmissionResult $result): void;
}
