<?php

namespace EduLazaro\IndexNow\Submitters;

use EduLazaro\IndexNow\Contracts\Submitter;
use EduLazaro\IndexNow\SubmissionResult;

class NullSubmitter implements Submitter
{
    /**
     * Discard the submission and report it as skipped.
     *
     * @param string $host
     * @param list<string> $urls
     * @return SubmissionResult
     */
    public function submit(string $host, array $urls): SubmissionResult
    {
        return SubmissionResult::skipped($host, array_values($urls), 'Discarded by the null submitter.');
    }
}
