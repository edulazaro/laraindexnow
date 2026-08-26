<?php

namespace EduLazaro\IndexNow\Contracts;

use EduLazaro\IndexNow\SubmissionResult;

interface Submitter
{
    /**
     * Submit a batch of URLs that all belong to the same host.
     *
     * @param list<string> $urls
     */
    public function submit(string $host, array $urls): SubmissionResult;
}
