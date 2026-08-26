<?php

namespace EduLazaro\IndexNow\Loggers;

use EduLazaro\IndexNow\Contracts\SubmissionLogger;
use EduLazaro\IndexNow\SubmissionResult;
use Illuminate\Support\Facades\Log;

class LogLogger implements SubmissionLogger
{
    /**
     * Create the logger.
     *
     * @param string|null $channel
     * @return void
     */
    public function __construct(protected ?string $channel = null)
    {
    }

    /**
     * Write the outcome to the log, at a level matching how it went.
     *
     * @param SubmissionResult $result
     * @return void
     */
    public function record(SubmissionResult $result): void
    {
        $logger = $this->channel ? Log::channel($this->channel) : Log::driver();

        $context = [
            'host' => $result->host,
            'urls' => $result->count(),
            'status' => $result->status,
        ];

        $message = 'IndexNow: ' . $result->message;

        match (true) {
            $result->failed() => $logger->warning($message, $context + ['url_list' => $result->urls]),
            $result->skipped => $logger->debug($message, $context),
            default => $logger->info($message, $context),
        };
    }
}
