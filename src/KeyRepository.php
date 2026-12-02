<?php

namespace EduLazaro\IndexNow;

use Illuminate\Support\Str;

/**
 * Resolves which IndexNow key belongs to which host, and where its key file
 * is expected to live.
 */
class KeyRepository
{
    /**
     * Create the resolver from the configured keys and hosts.
     *
     * @param array<string, string> $keys
     * @param string|null $fallback
     * @param string|null $keyLocation
     * @param list<string> $hosts
     * @param string|null $appUrl
     * @return void
     */
    public function __construct(
        protected array $keys = [],
        protected ?string $fallback = null,
        protected ?string $keyLocation = null,
        protected array $hosts = [],
        protected ?string $appUrl = null,
    ) {
    }

    /**
     * The key configured for a host, falling back to the shared one.
     *
     * @param string $host
     * @return string|null
     */
    public function forHost(string $host): ?string
    {
        $host = $this->normalize($host);

        foreach ($this->keys as $configured => $key) {
            if ($this->normalize($configured) === $host) {
                return $key;
            }
        }

        return $this->fallback;
    }

    /**
     * Every host this application is allowed to submit URLs for. Explicit
     * configuration wins; otherwise the keys map defines it; otherwise we fall
     * back to the host of app.url.
     *
     * @return list<string>
     */
    public function allowedHosts(): array
    {
        $hosts = $this->hosts !== []
            ? $this->hosts
            : ($this->keys !== [] ? array_keys($this->keys) : [$this->appHost()]);

        $hosts = array_map(fn ($host) => $this->normalize((string) $host), $hosts);

        return array_values(array_unique(array_filter($hosts)));
    }

    /**
     * Whether URLs of this host may be submitted at all.
     *
     * @param string $host
     * @return bool
     */
    public function allows(string $host): bool
    {
        return in_array($this->normalize($host), $this->allowedHosts(), true);
    }

    /**
     * The absolute URL where the key file must be publicly readable.
     *
     * @param string $host
     * @param string $scheme
     * @return string|null
     */
    public function locationFor(string $host, ?string $scheme = null): ?string
    {
        $key = $this->forHost($host);

        if (! $key) {
            return null;
        }

        if ($this->keyLocation) {
            return $this->keyLocation;
        }

        $base = $scheme !== null ? $scheme . '://' . $this->normalize($host) : $this->baseUrlFor($host);

        return $base . '/' . $key . '.txt';
    }

    /**
     * Where a host is served from: the application's own scheme and port when
     * the host is the application's, so a local server such as
     * `php artisan serve` on port 8000 can be verified, and https on the bare
     * host otherwise, which is what search engines expect.
     *
     * @param string $host
     * @return string
     */
    public function baseUrlFor(string $host): string
    {
        $host = $this->normalize($host);

        if ($host !== '' && $host === $this->appHost()) {
            $scheme = parse_url((string) $this->appUrl, PHP_URL_SCHEME) ?: 'https';
            $port = parse_url((string) $this->appUrl, PHP_URL_PORT);

            return $scheme . '://' . $host . ($port ? ':' . $port : '');
        }

        return 'https://' . $host;
    }

    /**
     * Only sent to the endpoint when the file is not at the default location.
     *
     * @return string|null
     */
    public function explicitLocation(): ?string
    {
        return $this->keyLocation;
    }

    /**
     * The host of the configured application URL.
     *
     * @return string
     */
    public function appHost(): string
    {
        return $this->normalize((string) parse_url((string) $this->appUrl, PHP_URL_HOST));
    }

    /**
     * A new random key of the given length.
     *
     * @param int $length
     * @return string
     */
    public static function generate(int $length = 32): string
    {
        return Str::lower(Str::random($length));
    }

    /**
     * Whether a key has the shape the protocol requires.
     *
     * @param string $key
     * @return bool
     */
    public static function isValid(string $key): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9\-]{8,128}$/', $key);
    }

    /**
     * Lowercase and trim a host so comparisons are stable.
     *
     * @param string $host
     * @return string
     */
    protected function normalize(string $host): string
    {
        return Str::lower(trim($host));
    }
}
