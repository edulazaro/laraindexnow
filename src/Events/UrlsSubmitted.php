<?php

namespace EduLazaro\IndexNow\Events;

use EduLazaro\IndexNow\SubmissionResult;

class UrlsSubmitted
{
    /**
     * Create the event.
     *
     * @param SubmissionResult $result
     * @return void
     */
    public function __construct(public readonly SubmissionResult $result)
    {
    }
}
