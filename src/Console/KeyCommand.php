<?php

namespace EduLazaro\IndexNow\Console;

use EduLazaro\IndexNow\KeyRepository;
use Illuminate\Console\Command;

class KeyCommand extends Command
{
    protected $signature = 'indexnow:key
        {--host= : The host this key is for, when you serve several domains}
        {--length=32 : Key length, between 8 and 128}';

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
        $this->line('  <fg=green;options=bold>Key generated.</> Add it to config/indexnow.php:');
        $this->newLine();

        if ($this->option('host')) {
            $this->line("      'keys' => [");
            $this->line("          '{$host}' => '{$key}',");
            $this->line('      ],');
        } else {
            $this->line("      'key' => '{$key}',");
        }

        $this->newLine();
        $this->line("  It must be publicly readable at <fg=cyan>https://{$host}/{$key}.txt</>");
        $this->line('  which this package serves for you while <fg=yellow>serve_key_file</> stays enabled.');
        $this->newLine();
        $this->line('  Then confirm it is reachable with <fg=cyan>php artisan indexnow:verify</>');
        $this->newLine();

        return self::SUCCESS;
    }
}
