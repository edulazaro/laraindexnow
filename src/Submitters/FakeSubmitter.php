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

    public function submit(string $host, array $urls): SubmissionResult
    {
        $result = SubmissionResult::success($host, array_values($urls), 200, 'Faked.');

        $this->submissions[] = $result;

        return $result;
    }

    /**
     * @return list<SubmissionResult>
     */
    public function submissions(): array
    {
        return $this->submissions;
    }

    /**
     * @return list<string>
     */
    public function submitted(): array
    {
        return array_values(array_unique(array_merge(
            [],
            ...array_map(static fn (SubmissionResult $result) => $result->urls, $this->submissions),
        )));
    }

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

    public function assertNotSubmitted(string $url): void
    {
        Assert::assertNotContains($url, $this->submitted(), "URL [{$url}] should not have been submitted to IndexNow.");
    }

    public function assertNothingSubmitted(): void
    {
        Assert::assertSame([], $this->submitted(), 'Expected no IndexNow submissions.');
    }

    public function assertSubmittedCount(int $count): void
    {
        Assert::assertCount($count, $this->submitted(), "Expected {$count} URLs submitted to IndexNow.");
    }

    public function reset(): void
    {
        $this->submissions = [];
    }
}
