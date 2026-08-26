<?php

namespace EduLazaro\IndexNow\Contracts;

use EduLazaro\IndexNow\SubmissionResult;

interface SubmissionLogger
{
    /**
     * Record the outcome of a submission.
     *
     * @param SubmissionResult $result
     * @return void
     */
    public function record(SubmissionResult $result): void;
}
