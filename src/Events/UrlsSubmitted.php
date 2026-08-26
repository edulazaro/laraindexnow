<?php

namespace EduLazaro\IndexNow\Events;

use EduLazaro\IndexNow\SubmissionResult;

class UrlsSubmitted
{
    public function __construct(public readonly SubmissionResult $result)
    {
    }
}
