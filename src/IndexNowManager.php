<?php

namespace EduLazaro\IndexNow;

use Closure;
use EduLazaro\IndexNow\Contracts\SubmissionLogger;
use EduLazaro\IndexNow\Contracts\Source;
use EduLazaro\IndexNow\Contracts\Submitter;
use EduLazaro\IndexNow\Events\SubmissionFailed;
use EduLazaro\IndexNow\Events\UrlsSubmitted;
use EduLazaro\IndexNow\Exceptions\RetryableSubmissionException;
use EduLazaro\IndexNow\Jobs\FlushBuffer;
use EduLazaro\IndexNow\Jobs\SubmitUrls;
use EduLazaro\IndexNow\Observers\IndexNowObserver;
use EduLazaro\IndexNow\Sources\LarablogSource;
use EduLazaro\IndexNow\Sources\ModelSource;
use EduLazaro\IndexNow\Sources\SitemapSource;
use EduLazaro\IndexNow\Submitters\FakeSubmitter;
use EduLazaro\IndexNow\Support\Dedupe;
use EduLazaro\IndexNow\Support\UrlBuffer;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class IndexNowManager
{
    /** @var array<class-string<Model>, list<Registration>> Several per model, combined with OR. */
    protected array $registrations = [];

    /** @var list<Source> Added with source() and sitemap(), in the order they were declared. */
    protected array $sources = [];

    /** How to address a Larablog post, when Larablog's routes are not the ones serving it. */
    protected ?Closure $larablogUrl = null;

    protected bool $paused = false;

    protected bool $faking = false;

    /**
     * Create the registrar and submission entry point.
     *
     * @param Application $app
     * @return void
     */
    public function __construct(protected Application $app)
    {
    }

    /**
     * Declare how a model maps onto URLs, and start observing it.
     *
     * Conditions on one registration are an AND: all of them have to hold.
     * Calling this again for the same model opens a second registration, and
     * those are an OR: a write is submitted when any of them wants it. That is
     * the way to describe a record that can become worth indexing through more
     * than one route, each with its own conditions.
     *
     *     IndexNow::track(Game::class)->url('games.show')
     *         ->whenLeft('gameplays', 0)->whenHolds('approved', true);
     *
     *     IndexNow::track(Game::class)->url('games.show')
     *         ->whenBecame('approved', true)->when(fn ($g) => $g->gameplays > 0);
     *
     * The model is observed once however many registrations it has, so a URL
     * is still submitted once per write no matter how many of them match.
     *
     * @param class-string<Model> $model
     * @param class-string<Policy>|null $policy
     * @return Registration
     */
    public function track(string $model, ?string $policy = null): Registration
    {
        if (! isset($this->registrations[$model])) {
            $model::observe(IndexNowObserver::class);

            $this->registrations[$model] = [];
        }

        return $this->registrations[$model][] = new Registration($model, $policy);
    }

    /**
     * The first registration covering a model, or null when it is not tracked.
     * Kept for the common case of one registration per model; use
     * registrationsFor() to see all of them.
     *
     * @param Model|class-string<Model> $model
     * @return Registration|null
     */
    public function registrationFor(Model|string $model): ?Registration
    {
        return $this->registrationsFor($model)[0] ?? null;
    }

    /**
     * Every registration covering a model, in the order they were declared.
     * They are an OR: a write is submitted when any of them wants it.
     *
     * Walks up the class hierarchy so a subclass of a tracked model is still
     * covered instead of falling through silently.
     *
     * @param Model|class-string<Model> $model
     * @return list<Registration>
     */
    public function registrationsFor(Model|string $model): array
    {
        $class = is_object($model) ? $model::class : $model;

        for ($current = $class; $current !== false; $current = get_parent_class($current)) {
            if (isset($this->registrations[$current])) {
                return $this->registrations[$current];
            }
        }

        return [];
    }

    /**
     * Every tracked model, keyed by class name, with its registrations in the
     * order they were declared.
     *
     * @return array<class-string<Model>, list<Registration>>
     */
    public function registrations(): array
    {
        return $this->registrations;
    }

    /**
     * Register a source of pages that change without an Eloquent write. It is
     * read by indexnow:due.
     *
     *     IndexNow::source(new MyDocsSource());
     *
     * @param Source $source
     * @return static
     */
    public function source(Source $source): static
    {
        $this->sources[] = $source;

        return $this;
    }

    /**
     * Register a sitemap as a source: the URLs whose <lastmod> falls inside the
     * window are the ones indexnow:due announces. URLs without a <lastmod> are
     * ignored, since there is no way to tell when they changed.
     *
     * @param string $url
     * @return static
     */
    public function sitemap(string $url): static
    {
        return $this->source(new SitemapSource($url));
    }

    /**
     * Tell the Larablog source how to address a post, for applications that
     * serve their posts through their own routes rather than Larablog's, or
     * with a different shape, such as a trailing slash. Return null to leave a
     * post out.
     *
     *     IndexNow::larablogUrls(fn (Post $post) => url($post->slug . '/'));
     *
     * @param Closure(\EduLazaro\Larablog\Post): (string|null) $resolver
     * @return static
     */
    public function larablogUrls(Closure $resolver): static
    {
        $this->larablogUrl = $resolver;

        return $this;
    }

    /**
     * Every source indexnow:due reads: the ones registered by hand, then every
     * tracked model that declared publishesAt(), then Larablog when it is
     * installed and not switched off in the configuration.
     *
     * Built on each call, so a model tracked after the application booted is
     * still included.
     *
     * @return list<Source>
     */
    public function sources(): array
    {
        $sources = $this->sources;

        foreach ($this->registrations as $registrations) {
            foreach ($registrations as $registration) {
                if ($registration->publishColumn() !== null) {
                    $sources[] = new ModelSource($registration);
                } elseif ($registration->changeColumn() !== null) {
                    throw new LogicException(
                        "changesAt() on [{$registration->model}] needs publishesAt(): without it the registration is not a source."
                    );
                }
            }
        }

        if (class_exists(\EduLazaro\Larablog\Larablog::class) && $this->config('sources.larablog', true)) {
            $sources[] = new LarablogSource($this->larablogUrl);
        }

        return $sources;
    }

    /**
     * Submit URLs honouring the configured strategy: buffered and queued by
     * default, inline when the queue is disabled.
     *
     * @param string|list<string> $urls
     * @return void
     */
    public function submit(string|array $urls): void
    {
        $urls = $this->prepare($urls);

        if ($urls === []) {
            return;
        }

        if (! $this->queueEnabled()) {
            $this->sendInline($urls);

            return;
        }

        $buffered = $this->buffer()->push($urls);

        $this->scheduleFlush(immediate: $buffered >= $this->maxUrls());
    }

    /**
     * Submit right now and hand back what the endpoint answered.
     *
     * @param string|list<string> $urls
     * @param bool $force
     * @return list<SubmissionResult>
     */
    public function submitNow(string|array $urls, bool $force = false): array
    {
        $urls = $this->prepare($urls, $force);

        if ($urls === []) {
            return [];
        }

        return $this->sendInline($urls);
    }

    /**
     * Resolve a model's URL through its registration and submit it.
     *
     * @param Model $model
     * @return void
     */
    public function submitModel(Model $model): void
    {
        $urls = [];

        foreach ($this->registrationsFor($model) as $registration) {
            $urls = array_merge(
                $urls,
                array_filter([$registration->urlFor($model)]),
                $registration->affectedUrls($model),
            );
        }

        $this->submit(array_values(array_unique($urls)));
    }

    /**
     * Hand whatever is buffered to the queue.
     *
     * @return int
     */
    public function flush(): int
    {
        $urls = $this->dedupe()->filter($this->buffer()->pull());

        if ($urls === []) {
            return 0;
        }

        if (! $this->queueEnabled()) {
            $this->sendInline($urls);

            return count($urls);
        }

        foreach ($this->batches($urls) as [$host, $chunk]) {
            $this->dispatch(new SubmitUrls($host, $chunk));
        }

        return count($urls);
    }

    /**
     * Send whatever is buffered without going through the queue.
     *
     * @return list<SubmissionResult>
     */
    public function flushNow(): array
    {
        $urls = $this->dedupe()->filter($this->buffer()->pull());

        return $urls === [] ? [] : $this->sendInline($urls);
    }

    /**
     * One request. This is what the queued job calls, so a retryable failure
     * bubbles up with the payload intact and the queue retries it.
     *
     * @param string $host
     * @param list<string> $urls
     * @return SubmissionResult
     */
    public function sendBatch(string $host, array $urls): SubmissionResult
    {
        try {
            $result = $this->submitter()->submit($host, $urls);
        } catch (RetryableSubmissionException $exception) {
            $failure = SubmissionResult::failure($host, $urls, null, $exception->getMessage());

            $this->logger()->record($failure);

            event(new SubmissionFailed($failure, $exception));

            throw $exception;
        }

        $this->logger()->record($result);

        if ($result->successful) {
            $this->dedupe()->mark($result->urls);

            event(new UrlsSubmitted($result));
        } elseif ($result->failed()) {
            event(new SubmissionFailed($result));
        }

        return $result;
    }

    /**
     * Run a callback with every submission suppressed. For imports, seeders
     * and backfills that would otherwise flood the endpoint.
     *
     * @param Closure $callback
     * @return mixed
     */
    public function withoutSubmissions(Closure $callback): mixed
    {
        $previous = $this->paused;

        $this->paused = true;

        try {
            return $callback();
        } finally {
            $this->paused = $previous;
        }
    }

    /**
     * Whether submissions are currently suppressed.
     *
     * @return bool
     */
    public function paused(): bool
    {
        return $this->paused;
    }

    /**
     * Whether submissions may happen at all here.
     *
     * @return bool
     */
    public function enabled(): bool
    {
        if (! $this->config('enabled', true)) {
            return false;
        }

        $environments = (array) $this->config('environments', ['production']);

        return $environments === [] || $this->app->environment($environments);
    }

    /**
     * Swap the transport for a recording double and stop queueing, so tests
     * can assert on what would have been submitted.
     *
     * @return FakeSubmitter
     */
    public function fake(): FakeSubmitter
    {
        $fake = new FakeSubmitter();

        $this->app->instance(Submitter::class, $fake);

        $this->faking = true;

        return $fake;
    }

    /**
     * The key resolver.
     *
     * @return KeyRepository
     */
    public function keys(): KeyRepository
    {
        return $this->app->make(KeyRepository::class);
    }

    /**
     * The buffer holding URLs between events and the queue.
     *
     * @return UrlBuffer
     */
    public function buffer(): UrlBuffer
    {
        return $this->app->make(UrlBuffer::class);
    }

    /**
     * The deduplication window.
     *
     * @return Dedupe
     */
    public function dedupe(): Dedupe
    {
        return $this->app->make(Dedupe::class);
    }

    /**
     * The configured transport.
     *
     * @return Submitter
     */
    public function submitter(): Submitter
    {
        return $this->app->make(Submitter::class);
    }

    /**
     * The configured submission logger.
     *
     * @return SubmissionLogger
     */
    public function logger(): SubmissionLogger
    {
        return $this->app->make(SubmissionLogger::class);
    }

    /**
     * Normalise, validate and filter a set of URLs before anything is sent.
     *
     * @param string|list<string> $urls
     * @param bool $force
     * @return list<string>
     */
    protected function prepare(string|array $urls, bool $force = false): array
    {
        if (! $this->enabled() || $this->paused) {
            return [];
        }

        $candidates = array_values(array_unique(array_filter(array_map(
            static fn ($url) => is_string($url) ? trim($url) : null,
            (array) $urls,
        ))));

        $keys = $this->keys();
        $valid = [];

        foreach ($candidates as $url) {
            $parts = parse_url($url);

            if (! is_array($parts) || empty($parts['host'])) {
                continue;
            }

            if (! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
                continue;
            }

            if (! $keys->allows($parts['host'])) {
                continue;
            }

            $valid[] = $url;
        }

        return $force ? $valid : $this->dedupe()->filter($valid);
    }

    /**
     * Send a set of URLs now, one request per host batch.
     *
     * @param list<string> $urls
     * @return list<SubmissionResult>
     */
    protected function sendInline(array $urls): array
    {
        $results = [];

        foreach ($this->batches($urls) as [$host, $chunk]) {
            $results[] = $this->sendBatch($host, $chunk);
        }

        return $results;
    }

    /**
     * Group by host and chunk to the protocol limit of 10000 URLs per request.
     *
     * @param list<string> $urls
     * @return list<array{0: string, 1: list<string>}>
     */
    protected function batches(array $urls): array
    {
        $grouped = [];

        foreach ($urls as $url) {
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));

            if ($host === '') {
                continue;
            }

            $grouped[$host][] = $url;
        }

        $batches = [];

        foreach ($grouped as $host => $hostUrls) {
            foreach (array_chunk($hostUrls, 10000) as $chunk) {
                $batches[] = [$host, array_values($chunk)];
            }
        }

        return $batches;
    }

    /**
     * Exactly one flush job per window. The marker is atomic, so a burst of
     * events does not queue a burst of jobs.
     *
     * @param bool $immediate
     * @return void
     */
    protected function scheduleFlush(bool $immediate = false): void
    {
        $marker = $this->config('buffer.key', 'indexnow:buffer') . ':scheduled';
        $delay = max((int) $this->config('buffer.delay', 60), 0);

        if ($immediate) {
            $this->cache()->forget($marker);

            $this->dispatch(new FlushBuffer());

            return;
        }

        if ($this->cache()->add($marker, true, max($delay, 1))) {
            $this->dispatch(new FlushBuffer(), $delay);
        }
    }

    /**
     * Queue a job on the configured connection and queue.
     *
     * @param object $job
     * @param int $delay
     * @return void
     */
    protected function dispatch(object $job, int $delay = 0): void
    {
        $pending = dispatch($job)
            ->onConnection($this->config('queue.connection'))
            ->onQueue($this->config('queue.queue'));

        if ($delay > 0) {
            $pending->delay($delay);
        }
    }

    /**
     * Whether submissions go through the queue.
     *
     * @return bool
     */
    protected function queueEnabled(): bool
    {
        return ! $this->faking && (bool) $this->config('queue.enabled', true);
    }

    /**
     * How many URLs the buffer may hold before flushing early.
     *
     * @return int
     */
    protected function maxUrls(): int
    {
        return max((int) $this->config('buffer.max_urls', 10000), 1);
    }

    /**
     * The cache store backing the buffer and the window.
     *
     * @return CacheRepository
     */
    protected function cache(): CacheRepository
    {
        return $this->app->make('cache')->store($this->config('buffer.store'));
    }

    /**
     * Read one of this package's settings.
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    protected function config(string $key, mixed $default = null): mixed
    {
        return $this->app->make('config')->get('indexnow.' . $key, $default);
    }
}
