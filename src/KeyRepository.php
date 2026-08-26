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
     * @param array<string, string> $keys
     * @param list<string> $hosts
     */
    public function __construct(
        protected array $keys = [],
        protected ?string $fallback = null,
        protected ?string $keyLocation = null,
        protected array $hosts = [],
        protected ?string $appUrl = null,
    ) {
    }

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

    public function allows(string $host): bool
    {
        return in_array($this->normalize($host), $this->allowedHosts(), true);
    }

    /**
     * The absolute URL where the key file must be publicly readable.
     */
    public function locationFor(string $host, string $scheme = 'https'): ?string
    {
        $key = $this->forHost($host);

        if (! $key) {
            return null;
        }

        if ($this->keyLocation) {
            return $this->keyLocation;
        }

        return $scheme . '://' . $this->normalize($host) . '/' . $key . '.txt';
    }

    /**
     * Only sent to the endpoint when the file is not at the default location.
     */
    public function explicitLocation(): ?string
    {
        return $this->keyLocation;
    }

    public function appHost(): string
    {
        return $this->normalize((string) parse_url((string) $this->appUrl, PHP_URL_HOST));
    }

    public static function generate(int $length = 32): string
    {
        return Str::lower(Str::random($length));
    }

    public static function isValid(string $key): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9\-]{8,128}$/', $key);
    }

    protected function normalize(string $host): string
    {
        return Str::lower(trim($host));
    }
}
