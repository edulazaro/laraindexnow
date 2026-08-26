<?php

namespace EduLazaro\IndexNow\Console;

use EduLazaro\IndexNow\IndexNowManager;
use EduLazaro\IndexNow\Registration;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * The answer to everything model events cannot see: mass updates through the
 * query builder, rows imported before the model was tracked, a first run on an
 * existing site.
 *
 * The indexable condition is evaluated in PHP, exactly the same condition the
 * observer uses, so there is no second version of the rule to keep in sync.
 */
class SyncCommand extends Command
{
    protected $signature = 'indexnow:sync
        {model : Tracked model, by class name or short name}
        {--chunk=500 : Rows read per query}
        {--batch=1000 : URLs collected before each submission}
        {--limit= : Stop after this many rows}
        {--queue : Buffer and let the queue send it instead of sending now}
        {--force : Ignore the deduplication window}
        {--dry-run : List what would be submitted and send nothing}';

    protected $description = 'Submit every indexable record of a tracked model';

    /**
     * Walk a tracked model and submit every indexable record.
     *
     * @param IndexNowManager $manager
     * @return int
     */
    public function handle(IndexNowManager $manager): int
    {
        $class = $this->resolveModel((string) $this->argument('model'), $manager);

        if (! $class) {
            $this->error('That model is not tracked by IndexNow.');
            $this->line('    Run `php artisan indexnow:models` to see the ones that are.');

            return self::FAILURE;
        }

        $registrations = $manager->registrationsFor($class);
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! $manager->enabled()) {
            $this->warn('IndexNow is disabled in this environment. Nothing was submitted.');

            return self::FAILURE;
        }

        $limit = $this->option('limit') ? max(1, (int) $this->option('limit')) : null;
        $batchSize = max(1, (int) $this->option('batch'));

        $total = $this->countRows($class, $limit);
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $urls = [];
        $seen = 0;
        $matched = 0;
        $submitted = 0;

        $class::query()->chunkById((int) $this->option('chunk'), function ($rows) use (
            $registrations, &$urls, &$seen, &$matched, &$submitted, $batchSize, $limit, $bar, $dryRun, $manager
        ) {
            foreach ($rows as $row) {
                $seen++;
                $bar->advance();

                // Registrations are an OR, so one URL per record however many
                // of them consider it indexable.
                $rowUrls = [];
                $setting = [];

                foreach ($registrations as $registration) {
                    if (! $registration->passes($row)) {
                        continue;
                    }

                    foreach ($this->urlsFor($registration, $row) as $url) {
                        $rowUrls[$url] = true;
                    }

                    $setting[] = $registration;
                }

                if ($rowUrls === []) {
                    continue;
                }

                // Not on a dry run: it reports what a real pass would submit,
                // and writing would make the pass after it report nothing.
                if (! $dryRun) {
                    foreach ($setting as $registration) {
                        $registration->applySet($row);
                    }
                }

                foreach (array_keys($rowUrls) as $url) {
                    $urls[] = $url;
                }

                $matched++;

                if (count($urls) >= $batchSize) {
                    $submitted += $this->send($manager, $urls, $dryRun);
                    $urls = [];
                }

                if ($limit && $seen >= $limit) {
                    return false;
                }
            }

            return true;
        });

        if ($urls !== []) {
            $submitted += $this->send($manager, $urls, $dryRun);
        }

        $bar->finish();
        $this->newLine(2);

        $this->components->twoColumnDetail('Rows read', (string) $seen);
        $this->components->twoColumnDetail('Indexable', (string) $matched);
        $this->components->twoColumnDetail($dryRun ? 'Would submit' : 'Submitted', (string) $submitted);

        if ($dryRun) {
            $this->newLine();
            $this->line('  Nothing left the application, this was a dry run.');
        }

        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * The URLs one record contributes to the backfill.
     *
     * @param Registration $registration
     * @param Model $model
     * @return list<string>
     */
    protected function urlsFor(Registration $registration, Model $model): array
    {
        $urls = array_filter([$registration->urlFor($model)]);

        return array_values($urls);
    }

    /**
     * Hand one batch over, or print it when this is a dry run.
     *
     * @param IndexNowManager $manager
     * @param list<string> $urls
     * @param bool $dryRun
     * @return int
     */
    protected function send(IndexNowManager $manager, array $urls, bool $dryRun): int
    {
        if ($dryRun) {
            foreach ($urls as $url) {
                $this->line("\n  " . $url);
            }

            return count($urls);
        }

        if ($this->option('queue')) {
            $manager->submit($urls);

            return count($urls);
        }

        $results = $manager->submitNow($urls, force: (bool) $this->option('force'));

        $sent = 0;

        foreach ($results as $result) {
            if (! $result->successful) {
                $this->newLine();
                $this->warn('  ' . $result->host . ': ' . $result->message);

                continue;
            }

            $sent += $result->count();
        }

        return $sent;
    }

    /**
     * How many rows the progress bar has to cover.
     *
     * @param string $class
     * @param int|null $limit
     * @return int
     */
    protected function countRows(string $class, ?int $limit): int
    {
        $count = $class::query()->count();

        return $limit ? min($count, $limit) : $count;
    }

    /**
     * Find the tracked model behind a class name or a short name.
     *
     * @param string $name
     * @param IndexNowManager $manager
     * @return class-string<Model>|null
     */
    protected function resolveModel(string $name, IndexNowManager $manager): ?string
    {
        $registrations = $manager->registrations();

        if (isset($registrations[$name])) {
            return $name;
        }

        foreach (array_keys($registrations) as $class) {
            if (Str::lower(class_basename($class)) === Str::lower($name)) {
                return $class;
            }
        }

        return null;
    }
}
