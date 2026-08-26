<?php

namespace EduLazaro\IndexNow\Console;

use EduLazaro\IndexNow\IndexNowManager;
use Illuminate\Console\Command;

class SubmitCommand extends Command
{
    protected $signature = 'indexnow:submit
        {url* : One or more absolute URLs}
        {--queue : Buffer and let the queue send it instead of sending now}
        {--force : Ignore the deduplication window}';

    protected $description = 'Submit URLs to IndexNow';

    /**
     * Submit the given URLs, inline unless told otherwise.
     *
     * @param IndexNowManager $manager
     * @return int
     */
    public function handle(IndexNowManager $manager): int
    {
        $urls = (array) $this->argument('url');

        if (! $manager->enabled()) {
            $this->warn('IndexNow is disabled in this environment. Nothing was submitted.');
            $this->line('    See indexnow.enabled and indexnow.environments.');

            return self::FAILURE;
        }

        if ($this->option('queue')) {
            $manager->submit($urls);

            $this->info('Queued ' . count($urls) . ' URL(s).');

            return self::SUCCESS;
        }

        $results = $manager->submitNow($urls, force: (bool) $this->option('force'));

        if ($results === []) {
            $this->warn('Nothing was submitted: the URLs were filtered out.');
            $this->line('    Either the host is not allowed, the URL is malformed, or it was submitted recently.');
            $this->line('    Pass --force to ignore the deduplication window.');

            return self::FAILURE;
        }

        $failed = false;

        foreach ($results as $result) {
            $status = $result->successful ? '<fg=green>ok</>' : '<fg=red>failed</>';

            $this->components->twoColumnDetail("{$result->host} ({$result->count()} URLs)", $status);
            $this->line('    ' . $result->message);

            $failed = $failed || ! $result->successful;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
