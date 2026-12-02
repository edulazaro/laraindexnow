<?php

namespace EduLazaro\IndexNow;

use EduLazaro\IndexNow\Console\DueCommand;
use EduLazaro\IndexNow\Console\FlushCommand;
use EduLazaro\IndexNow\Console\KeyCommand;
use EduLazaro\IndexNow\Console\ModelsCommand;
use EduLazaro\IndexNow\Console\SubmitCommand;
use EduLazaro\IndexNow\Console\SyncCommand;
use EduLazaro\IndexNow\Console\VerifyCommand;
use EduLazaro\IndexNow\Contracts\SubmissionLogger;
use EduLazaro\IndexNow\Contracts\Submitter;
use EduLazaro\IndexNow\Http\Controllers\KeyFileController;
use EduLazaro\IndexNow\Loggers\DatabaseLogger;
use EduLazaro\IndexNow\Loggers\LogLogger;
use EduLazaro\IndexNow\Loggers\NullLogger;
use EduLazaro\IndexNow\Submitters\HttpSubmitter;
use EduLazaro\IndexNow\Submitters\NullSubmitter;
use EduLazaro\IndexNow\Support\Dedupe;
use EduLazaro\IndexNow\Support\UrlBuffer;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class IndexNowServiceProvider extends ServiceProvider
{
    /**
     * Register the package's bindings.
     *
     * @return void
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/indexnow.php', 'indexnow');

        $this->app->singleton(IndexNowManager::class, fn ($app) => new IndexNowManager($app));

        $this->app->alias(IndexNowManager::class, 'indexnow');

        $this->app->singleton(KeyRepository::class, function ($app) {
            $config = $app['config'];

            return new KeyRepository(
                keys: (array) $config->get('indexnow.keys', []),
                fallback: $config->get('indexnow.key'),
                keyLocation: $config->get('indexnow.key_location'),
                hosts: (array) $config->get('indexnow.hosts', []),
                appUrl: $config->get('app.url'),
            );
        });

        $this->app->singleton(UrlBuffer::class, function ($app) {
            $config = $app['config'];

            return new UrlBuffer(
                cache: $app['cache']->store($config->get('indexnow.buffer.store')),
                key: $config->get('indexnow.buffer.key', 'indexnow:buffer'),
                max: (int) $config->get('indexnow.buffer.max_urls', 10000),
            );
        });

        $this->app->singleton(Dedupe::class, function ($app) {
            $config = $app['config'];

            return new Dedupe(
                cache: $app['cache']->store($config->get('indexnow.buffer.store')),
                enabled: (bool) $config->get('indexnow.dedupe.enabled', true),
                ttl: (int) $config->get('indexnow.dedupe.ttl', 3600),
                prefix: $config->get('indexnow.dedupe.prefix', 'indexnow:sent:'),
            );
        });

        $this->app->singleton(Submitter::class, function ($app) {
            $config = $app['config'];

            return match ($config->get('indexnow.driver', 'http')) {
                'null' => new NullSubmitter(),
                default => new HttpSubmitter(
                    keys: $app->make(KeyRepository::class),
                    endpoint: $config->get('indexnow.endpoint', 'https://api.indexnow.org/indexnow'),
                    timeout: (int) $config->get('indexnow.timeout', 10),
                ),
            };
        });

        $this->app->singleton(SubmissionLogger::class, function ($app) {
            $config = $app['config'];

            return match ($config->get('indexnow.log', 'null')) {
                'log' => new LogLogger($config->get('indexnow.log_channel')),
                'database' => new DatabaseLogger(),
                default => new NullLogger(),
            };
        });
    }

    /**
     * Publish the package's files and register its route and commands.
     *
     * @return void
     */
    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/indexnow.php' => config_path('indexnow.php'),
        ], 'indexnow-config');

        $this->publishes([
            __DIR__ . '/../database/migrations/create_indexnow_submissions_table.php.stub' => database_path(
                'migrations/' . date('Y_m_d_His') . '_create_indexnow_submissions_table.php',
            ),
        ], 'indexnow-migrations');

        $this->registerKeyFileRoute();

        if ($this->app->runningInConsole()) {
            $this->commands([
                KeyCommand::class,
                VerifyCommand::class,
                SubmitCommand::class,
                SyncCommand::class,
                DueCommand::class,
                FlushCommand::class,
                ModelsCommand::class,
            ]);
        }
    }

    /**
     * The pattern is tight enough that it cannot swallow an application route:
     * it only matches a key shaped segment ending in .txt at the root.
     *
     * @return void
     */
    protected function registerKeyFileRoute(): void
    {
        if (! $this->app['config']->get('indexnow.serve_key_file', true)) {
            return;
        }

        Route::get('/{indexnow_key}.txt', KeyFileController::class)
            ->where('indexnow_key', '[A-Za-z0-9\-]{8,128}')
            ->name('indexnow.key-file');
    }
}
