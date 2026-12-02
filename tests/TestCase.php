<?php

namespace EduLazaro\IndexNow\Tests;

use EduLazaro\IndexNow\IndexNowServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [IndexNowServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.url', 'https://example.com');
        $app['config']->set('app.env', 'production');
        $app['config']->set('indexnow.key', 'testkey0123456789abcdef');
        $app['config']->set('indexnow.environments', ['production', 'testing']);
        $app['config']->set('indexnow.queue.enabled', false);
        $app['config']->set('indexnow.dedupe.enabled', false);
        $app['config']->set('database.default', 'testing');
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->nullable();
            $table->string('status')->default('draft');
            $table->boolean('published')->default(false);
            $table->string('review')->nullable();
            $table->unsignedInteger('views')->default(0);
            $table->timestamp('published_at')->nullable();
            $table->timestamp('content_updated_at')->nullable();
            $table->json('tags')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }
}
