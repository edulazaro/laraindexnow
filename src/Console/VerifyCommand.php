<?php

namespace EduLazaro\IndexNow\Console;

use EduLazaro\IndexNow\KeyRepository;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * An unreachable key file is the single most common reason for a 403, and the
 * endpoint gives no clue about which part failed. This checks it directly.
 */
class VerifyCommand extends Command
{
    protected $signature = 'indexnow:verify {--host= : Check only this host}';

    protected $description = 'Check that the IndexNow key file is publicly readable';

    /**
     * Check every configured host, or only the one given.
     *
     * @param KeyRepository $keys
     * @return int
     */
    public function handle(KeyRepository $keys): int
    {
        $hosts = $this->option('host') ? [$this->option('host')] : $keys->allowedHosts();

        if ($hosts === []) {
            $this->error('No hosts configured. Set indexnow.key or indexnow.keys first.');

            return self::FAILURE;
        }

        $failed = false;

        foreach ($hosts as $host) {
            $failed = ! $this->verify($host, $keys) || $failed;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Fetch one host's key file and report what came back.
     *
     * @param string $host
     * @param KeyRepository $keys
     * @return bool
     */
    protected function verify(string $host, KeyRepository $keys): bool
    {
        $key = $keys->forHost($host);

        if (! $key) {
            $this->components->twoColumnDetail($host, '<fg=red>no key configured</>');

            return false;
        }

        if (! KeyRepository::isValid($key)) {
            $this->components->twoColumnDetail($host, '<fg=red>malformed key</>');
            $this->line('    A key is 8 to 128 characters of letters, numbers and dashes.');

            return false;
        }

        $location = $keys->locationFor($host);

        try {
            $response = Http::timeout(10)->get($location);
        } catch (ConnectionException $exception) {
            $this->components->twoColumnDetail($host, '<fg=red>unreachable</>');
            $this->line('    ' . $location);
            $this->line('    ' . $exception->getMessage());

            return false;
        }

        if (! $response->successful()) {
            $this->components->twoColumnDetail($host, "<fg=red>HTTP {$response->status()}</>");
            $this->line('    ' . $location);

            return false;
        }

        if (trim($response->body()) !== $key) {
            $this->components->twoColumnDetail($host, '<fg=red>wrong contents</>');
            $this->line('    ' . $location);
            $this->line('    expected [' . $key . '], found [' . trim($response->body()) . ']');

            return false;
        }

        $this->components->twoColumnDetail($host, '<fg=green>ok</>');
        $this->line('    ' . $location);

        return true;
    }
}
