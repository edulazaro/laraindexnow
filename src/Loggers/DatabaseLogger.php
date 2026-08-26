<?php

namespace EduLazaro\IndexNow\Loggers;

use EduLazaro\IndexNow\Contracts\SubmissionLogger;
use EduLazaro\IndexNow\Models\Submission;
use EduLazaro\IndexNow\SubmissionResult;

/**
 * One row per request, not per URL: a flush of ten thousand URLs should not
 * write ten thousand rows to answer "what happened last Tuesday".
 */
class DatabaseLogger implements SubmissionLogger
{
    /**
     * Store the outcome as one row.
     *
     * @param SubmissionResult $result
     * @return void
     */
    public function record(SubmissionResult $result): void
    {
        Submission::create([
            'host' => $result->host,
            'url_count' => $result->count(),
            'urls' => $result->urls,
            'status' => $result->status,
            'successful' => $result->successful,
            'skipped' => $result->skipped,
            'message' => $result->message,
        ]);
    }
}
