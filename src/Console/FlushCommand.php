<?php

namespace EduLazaro\IndexNow\Console;

use EduLazaro\IndexNow\IndexNowManager;
use Illuminate\Console\Command;

class FlushCommand extends Command
{
    protected $signature = 'indexnow:flush {--queue : Hand the buffer to the queue instead of sending now}';

    protected $description = 'Send whatever is waiting in the IndexNow buffer';

    /**
     * Send or queue whatever is waiting in the buffer.
     *
     * @param IndexNowManager $manager
     * @return int
     */
    public function handle(IndexNowManager $manager): int
    {
        $buffered = $manager->buffer()->count();

        if ($buffered === 0) {
            $this->info('The buffer is empty.');

            return self::SUCCESS;
        }

        if ($this->option('queue')) {
            $this->info('Queued ' . $manager->flush() . ' URL(s).');

            return self::SUCCESS;
        }

        $results = $manager->flushNow();

        foreach ($results as $result) {
            $this->components->twoColumnDetail(
                "{$result->host} ({$result->count()} URLs)",
                $result->successful ? '<fg=green>ok</>' : '<fg=red>failed</>',
            );
            $this->line('    ' . $result->message);
        }

        return self::SUCCESS;
    }
}
