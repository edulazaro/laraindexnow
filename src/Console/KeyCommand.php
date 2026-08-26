<?php

namespace EduLazaro\IndexNow\Console;

use EduLazaro\IndexNow\KeyRepository;
use Illuminate\Console\Command;

class KeyCommand extends Command
{
    protected $signature = 'indexnow:key
        {--host= : The host this key is for, when you serve several domains}
        {--length=32 : Key length, between 8 and 128}
        {--file : Also write public/<key>.txt, served without booting the framework}';

    protected $description = 'Generate an IndexNow key and show where it has to be published';

    /**
     * Generate a key and print where it has to be published.
     *
     * @param KeyRepository $keys
     * @return int
     */
    public function handle(KeyRepository $keys): int
    {
        $length = max(8, min(128, (int) $this->option('length')));
        $host = $this->option('host') ?: $keys->appHost();

        if ($existing = $keys->forHost($host)) {
            $this->warn("Host [{$host}] already has a key configured: {$existing}");
            $this->newLine();

            if (! $this->confirm('Generate a new one anyway?', false)) {
                return self::SUCCESS;
            }
        }

        $key = KeyRepository::generate($length);

        $this->newLine();

        // A key nobody configured does nothing at all, and the key file route
        // would 404 on top of it, so writing the config is the command's job
        // rather than a line to copy by hand.
        $written = $this->option('host') ? false : $this->writeConfig($existing, $key);

        if ($written) {
            $this->line("  <fg=green;options=bold>Key generated</> and written to config/indexnow.php:");
            $this->newLine();
            $this->line("      'key' => '{$key}',");
        } else {
            $this->line('  <fg=green;options=bold>Key generated.</> Add it to config/indexnow.php:');
            $this->newLine();

            if ($this->option('host')) {
                $this->line("      'keys' => [");
                $this->line("          '{$host}' => '{$key}',");
                $this->line('      ],');
            } else {
                $this->line("      'key' => '{$key}',");
            }
        }

        $this->newLine();
        $this->line("  It must be publicly readable at <fg=cyan>https://{$host}/{$key}.txt</>");
        $this->line('  which this package serves for you while <fg=yellow>serve_key_file</> stays enabled.');
        $this->newLine();

        if ($this->option('file')) {
            $this->writeKeyFile($key);
        } else {
            $this->line('  Pass <fg=cyan>--file</> to write it to public/ as well, so a search engine');
            $this->line('  can still read it while the application is down for maintenance.');
            $this->newLine();
        }
        $this->line('  Then confirm it is reachable with <fg=cyan>php artisan indexnow:verify</>');
        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * Write the key into the published config file.
     *
     * The value is matched exactly, either the `null` it ships as or the key
     * that is configured right now, rather than by looking for `'key' =>`:
     * that string appears again further down under `buffer`, and a loose match
     * would rename the cache entry instead.
     *
     * @param string|null $existing The key configured before this one, if any.
     * @param string $key
     * @return bool Whether the file was written.
     */
    protected function writeConfig(?string $existing, string $key): bool
    {
        $path = config_path('indexnow.php');

        if (! is_file($path)) {
            $this->warn('  config/indexnow.php is not there yet. Publish it first:');
            $this->line('      php artisan vendor:publish --tag=indexnow-config');
            $this->newLine();

            return false;
        }

        $contents = (string) @file_get_contents($path);
        $target = $existing === null ? "'key' => null" : "'key' => '{$existing}'";

        if (substr_count($contents, $target) !== 1) {
            $this->warn('  Could not find a single place to write the key in config/indexnow.php,');
            $this->line('  so it was left alone. Set it by hand:');
            $this->newLine();

            return false;
        }

        $contents = str_replace($target, "'key' => '{$key}'", $contents);

        if (@file_put_contents($path, $contents) === false) {
            $this->error('  Could not write ' . $path . '. Check the permissions.');
            $this->newLine();

            return false;
        }

        // A cached config would keep serving the old key, and on a fresh install
        // there is no key to serve at all.
        $this->callSilently('config:clear');

        return true;
    }

    /**
     * Write the key file into public/, next to whatever else the web server
     * hands over without going through PHP.
     *
     * The route this package registers covers the same URL and is enough on an
     * ordinary day. A real file is what keeps the key readable on the days that
     * are not ordinary: `artisan down` answers every route with a 503, and a
     * search engine that checks the key during a deploy would be told the key
     * is gone. This one is served by the web server, so it survives that, a
     * fatal error, and a half finished composer install.
     *
     * @param string $key
     * @return void
     */
    protected function writeKeyFile(string $key): void
    {
        $path = public_path($key . '.txt');

        foreach ($this->staleKeyFiles($key) as $stale) {
            $this->warn('  There is already a key file at public/' . basename($stale));
            $this->line('  Delete it once the new key is live, or an old key stays claimable.');
            $this->newLine();
        }

        if (! is_dir(dirname($path))) {
            $this->error('  public/ is not there, so the key file was not written.');
            $this->newLine();

            return;
        }

        if (@file_put_contents($path, $key) === false) {
            $this->error('  Could not write ' . $path . '. Check the permissions.');
            $this->newLine();

            return;
        }

        $this->line('  <fg=green;options=bold>Written</> to <fg=cyan>public/' . $key . '.txt</>');
        $this->line('  Commit it, or generate it again on the server after deploying.');
        $this->newLine();
    }

    /**
     * Key files already sitting in public/ that are not the one just generated.
     *
     * What makes a file an IndexNow key file is that it holds its own name, so
     * that is what gets checked rather than the name alone: plenty of sites
     * keep a BingSiteAuth.txt or an ads.txt, and those would otherwise be
     * reported as stale keys.
     *
     * @param string $key
     * @return list<string>
     */
    protected function staleKeyFiles(string $key): array
    {
        $found = glob(public_path('*.txt')) ?: [];

        return array_values(array_filter($found, static function (string $path) use ($key) {
            $name = basename($path, '.txt');

            if ($name === $key || ! KeyRepository::isValid($name)) {
                return false;
            }

            return trim((string) @file_get_contents($path)) === $name;
        }));
    }
}
