<?php

namespace EduLazaro\IndexNow\Submitters;

use Closure;
use EduLazaro\IndexNow\Contracts\Submitter;
use EduLazaro\IndexNow\SubmissionResult;
use PHPUnit\Framework\Assert;

/**
 * Records submissions instead of sending them. Returned by IndexNow::fake().
 */
class FakeSubmitter implements Submitter
{
    /** @var list<SubmissionResult> */
    protected array $submissions = [];

    /**
     * Record the submission instead of sending it.
     *
     * @param string $host
     * @param list<string> $urls
     * @return SubmissionResult
     */
    public function submit(string $host, array $urls): SubmissionResult
    {
        $result = SubmissionResult::success($host, array_values($urls), 200, 'Faked.');

        $this->submissions[] = $result;

        return $result;
    }

    /**
     * Every recorded submission, in order.
     *
     * @return list<SubmissionResult>
     */
    public function submissions(): array
    {
        return $this->submissions;
    }

    /**
     * Every distinct URL recorded across all submissions.
     *
     * @return list<string>
     */
    public function submitted(): array
    {
        return array_values(array_unique(array_merge(
            [],
            ...array_map(static fn (SubmissionResult $result) => $result->urls, $this->submissions),
        )));
    }

    /**
     * Assert that a URL was submitted.
     *
     * @param string|Closure $url
     * @return void
     */
    public function assertSubmitted(string|Closure $url): void
    {
        $submitted = $this->submitted();

        $matches = $url instanceof Closure
            ? array_filter($submitted, $url)
            : array_filter($submitted, static fn ($candidate) => $candidate === $url);

        Assert::assertNotEmpty($matches, sprintf(
            "Expected URL was not submitted to IndexNow.\nSubmitted:\n  %s",
            $submitted === [] ? '(nothing)' : implode("\n  ", $submitted),
        ));
    }

    /**
     * Assert that a URL was not submitted.
     *
     * @param string $url
     * @return void
     */
    public function assertNotSubmitted(string $url): void
    {
        Assert::assertNotContains($url, $this->submitted(), "URL [{$url}] should not have been submitted to IndexNow.");
    }

    /**
     * Assert that nothing was submitted at all.
     *
     * @return void
     */
    public function assertNothingSubmitted(): void
    {
        Assert::assertSame([], $this->submitted(), 'Expected no IndexNow submissions.');
    }

    /**
     * Assert how many distinct URLs were submitted.
     *
     * @param int $count
     * @return void
     */
    public function assertSubmittedCount(int $count): void
    {
        Assert::assertCount($count, $this->submitted(), "Expected {$count} URLs submitted to IndexNow.");
    }

    /**
     * Forget everything recorded so far.
     *
     * @return void
     */
    public function reset(): void
    {
        $this->submissions = [];
    }
}
