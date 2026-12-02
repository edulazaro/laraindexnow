<?php

namespace EduLazaro\IndexNow\Console;

use Carbon\CarbonImmutable;
use EduLazaro\IndexNow\Exceptions\RetryableSubmissionException;
use EduLazaro\IndexNow\IndexNowManager;
use EduLazaro\IndexNow\Page;
use Illuminate\Console\Command;
use Throwable;

/**
 * Announces what became public or changed without a write the observers could
 * see: scheduled content whose date simply passed, Markdown posts, a sitemap.
 *
 * It is a time window with no memory. On every run it asks each source for the
 * pages that became public or changed in the last --hours hours, up to now, and
 * submits them through the same inline path as indexnow:submit, so batching,
 * the environment guard, the transport, logging, events and the deduplication
 * window all apply. It records nothing.
 *
 * The window should be a little longer than the interval the command is
 * scheduled at, so a late run leaves no gap, and resubmitting a URL is
 * harmless. The cost of having no memory is that a run missed for longer than
 * the window is never made up for. Schedule it, it does not schedule itself:
 *
 *     Schedule::command('indexnow:due')->dailyAt('00:05')->withoutOverlapping();
 */
class DueCommand extends Command
{
    /** The protocol allows this many URLs per request. */
    protected const CHUNK = 10000;

    protected $signature = 'indexnow:due
        {--hours= : How many hours to look back, instead of the configured due.hours}
        {--dry-run : List what would be submitted and send nothing}';

    protected $description = 'Submit the pages that became public or changed without an Eloquent write';

    protected bool $failed = false;

    /**
     * Collect the pages of the window and submit them.
     *
     * @param IndexNowManager $manager
     * @return int
     */
    public function handle(IndexNowManager $manager): int
    {
        $this->failed = false;

        $hours = $this->hours();

        if ($hours === null) {
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        // Not a failure: a staging machine running this on a schedule is
        // expected, and it must not report an error every day.
        if (! $dryRun && ! $manager->enabled()) {
            $this->warn('IndexNow is disabled in this environment. Nothing was submitted.');
            $this->line('    See indexnow.enabled and indexnow.environments.');

            return self::SUCCESS;
        }

        $since = CarbonImmutable::now()->subHours($hours);
        $pages = $this->collect($manager, $since);

        $this->components->twoColumnDetail('Since', $since->toDateTimeString());
        $this->components->twoColumnDetail($dryRun ? 'Would submit' : 'Pages found', (string) count($pages));

        if ($pages === []) {
            $this->newLine();
            $this->info('Nothing to announce.');

            return $this->failed ? self::FAILURE : self::SUCCESS;
        }

        $this->newLine();

        $dryRun ? $this->list($pages) : $this->send($manager, $pages);

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * The window in hours: --hours when given, the configuration otherwise.
     * Null, after saying why, when --hours cannot be used.
     *
     * @return int|null
     */
    protected function hours(): ?int
    {
        $given = $this->option('hours');

        if ($given === null || $given === '') {
            return max(1, (int) config('indexnow.due.hours', 25));
        }

        if (! ctype_digit((string) $given) || (int) $given < 1) {
            $this->error('--hours has to be a whole number of at least 1.');

            return null;
        }

        return (int) $given;
    }

    /**
     * Every page the sources report, one per URL.
     *
     * A source that fails is reported and skipped: the others still run, and
     * the exit code says something went wrong.
     *
     * @param IndexNowManager $manager
     * @param CarbonImmutable $since
     * @return array<string, Page>
     */
    protected function collect(IndexNowManager $manager, CarbonImmutable $since): array
    {
        $now = CarbonImmutable::now();
        $pages = [];

        foreach ($manager->sources() as $source) {
            try {
                foreach ($source->changedSince($since) as $page) {
                    $url = trim($page->url);

                    // The contract forbids it, but a source is application code.
                    if ($url === '' || $page->changedAt > $now) {
                        continue;
                    }

                    if (! isset($pages[$url]) || $page->changedAt > $pages[$url]->changedAt) {
                        $pages[$url] = new Page($url, $page->changedAt);
                    }
                }
            } catch (Throwable $exception) {
                $this->failed = true;

                $this->error($source::class . ' failed: ' . $exception->getMessage());
            }
        }

        return $pages;
    }

    /**
     * Print what a real run would send.
     *
     * @param array<string, Page> $pages
     * @return void
     */
    protected function list(array $pages): void
    {
        foreach ($this->byHost($pages) as $host => $hostPages) {
            $this->components->twoColumnDetail("{$host} (" . count($hostPages) . ' URLs)', '<fg=yellow>dry run</>');

            foreach ($hostPages as $page) {
                $this->line('    ' . $page->url . '  <fg=gray>' . $page->changedAt->toDateTimeString() . '</>');
            }
        }

        $this->newLine();
        $this->line('  Nothing left the application, this was a dry run.');
        $this->line('  The deduplication window and the allowed hosts are applied when sending.');
    }

    /**
     * Send per host and print what the endpoint answered.
     *
     * @param IndexNowManager $manager
     * @param array<string, Page> $pages
     * @return void
     */
    protected function send(IndexNowManager $manager, array $pages): void
    {
        $sent = 0;

        foreach ($this->byHost($pages) as $host => $hostPages) {
            foreach (array_chunk(array_keys($hostPages), self::CHUNK) as $urls) {
                try {
                    $results = $manager->submitNow($urls);
                } catch (RetryableSubmissionException $exception) {
                    $this->failed = true;

                    $this->components->twoColumnDetail("{$host} (" . count($urls) . ' URLs)', '<fg=red>failed</>');
                    $this->line('    ' . $exception->getMessage());

                    continue;
                }

                foreach ($results as $result) {
                    $status = match (true) {
                        $result->successful => '<fg=green>ok</>',
                        $result->skipped => '<fg=yellow>skipped</>',
                        default => '<fg=red>failed</>',
                    };

                    $this->failed = $this->failed || $result->failed();
                    $sent += $result->successful ? $result->count() : 0;

                    $this->components->twoColumnDetail("{$result->host} ({$result->count()} URLs)", $status);
                    $this->line('    ' . $result->message);
                }
            }
        }

        if ($sent < count($pages)) {
            $this->newLine();
            $this->line('  ' . $sent . ' of ' . count($pages) . ' URL(s) were accepted. The rest were held back by the deduplication window, belong to a host with no key, or failed.');
        }
    }

    /**
     * Pages grouped by host, the way they are sent.
     *
     * @param array<string, Page> $pages
     * @return array<string, array<string, Page>>
     */
    protected function byHost(array $pages): array
    {
        $grouped = [];

        foreach ($pages as $url => $page) {
            $grouped[$page->host()][$url] = $page;
        }

        ksort($grouped);

        return $grouped;
    }
}
