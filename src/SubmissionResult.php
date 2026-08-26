<?php

namespace EduLazaro\IndexNow;

/**
 * The outcome of one submission request.
 */
final class SubmissionResult
{
    /**
     * Create the result of one submission.
     *
     * @param string $host
     * @param list<string> $urls
     * @param bool $successful
     * @param int|null $status
     * @param string $message
     * @param bool $skipped
     * @return void
     */
    public function __construct(
        public readonly string $host,
        public readonly array $urls,
        public readonly bool $successful,
        public readonly ?int $status = null,
        public readonly string $message = '',
        public readonly bool $skipped = false,
    ) {
    }

    /**
     * A submission the endpoint accepted.
     *
     * @param string $host
     * @param list<string> $urls
     * @param int $status
     * @param string $message
     * @return self
     */
    public static function success(string $host, array $urls, int $status, string $message): self
    {
        return new self($host, $urls, true, $status, $message);
    }

    /**
     * A submission the endpoint rejected.
     *
     * @param string $host
     * @param list<string> $urls
     * @param int|null $status
     * @param string $message
     * @return self
     */
    public static function failure(string $host, array $urls, ?int $status, string $message): self
    {
        return new self($host, $urls, false, $status, $message);
    }

    /**
     * A submission that never left the application: no key, host not allowed,
     * package disabled. Not a failure, there is nothing to retry.
     *
     * @param string $host
     * @param list<string> $urls
     * @param string $message
     * @return self
     */
    public static function skipped(string $host, array $urls, string $message): self
    {
        return new self($host, $urls, false, null, $message, true);
    }

    /**
     * Whether this is a genuine failure rather than a skip.
     *
     * @return bool
     */
    public function failed(): bool
    {
        return ! $this->successful && ! $this->skipped;
    }

    /**
     * How many URLs this result covers.
     *
     * @return int
     */
    public function count(): int
    {
        return count($this->urls);
    }

    /**
     * The result as an array, for logging.
     *
     * @return array
     */
    public function toArray(): array
    {
        return [
            'host' => $this->host,
            'urls' => $this->urls,
            'url_count' => $this->count(),
            'successful' => $this->successful,
            'skipped' => $this->skipped,
            'status' => $this->status,
            'message' => $this->message,
        ];
    }
}
