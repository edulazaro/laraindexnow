<?php

namespace EduLazaro\IndexNow\Exceptions;

/**
 * Thrown for failures worth trying again: rate limiting, a server error on the
 * endpoint, a connection problem. A rejected key or a malformed URL is not
 * retryable and never raises this.
 */
class RetryableSubmissionException extends IndexNowException
{
    /**
     * Create the exception carrying what failed and when to try again.
     *
     * @param string $message
     * @param string $host
     * @param list<string> $urls
     * @param int|null $retryAfter
     * @return void
     */
    public function __construct(
        string $message,
        public readonly string $host,
        public readonly array $urls,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }
}
