<?php

namespace EduLazaro\IndexNow;

/**
 * The outcome of one submission request.
 */
final class SubmissionResult
{
    /**
     * @param list<string> $urls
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
     * @param list<string> $urls
     */
    public static function success(string $host, array $urls, int $status, string $message): self
    {
        return new self($host, $urls, true, $status, $message);
    }

    /**
     * @param list<string> $urls
     */
    public static function failure(string $host, array $urls, ?int $status, string $message): self
    {
        return new self($host, $urls, false, $status, $message);
    }

    /**
     * A submission that never left the application: no key, host not allowed,
     * package disabled. Not a failure, there is nothing to retry.
     *
     * @param list<string> $urls
     */
    public static function skipped(string $host, array $urls, string $message): self
    {
        return new self($host, $urls, false, null, $message, true);
    }

    public function failed(): bool
    {
        return ! $this->successful && ! $this->skipped;
    }

    public function count(): int
    {
        return count($this->urls);
    }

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
