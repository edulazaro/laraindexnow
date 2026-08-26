<?php

namespace EduLazaro\IndexNow\Loggers;

use EduLazaro\IndexNow\Contracts\SubmissionLogger;
use EduLazaro\IndexNow\SubmissionResult;
use Illuminate\Support\Facades\Log;

class LogLogger implements SubmissionLogger
{
    public function __construct(protected ?string $channel = null)
    {
    }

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
