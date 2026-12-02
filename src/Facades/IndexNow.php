<?php

namespace EduLazaro\IndexNow\Facades;

use EduLazaro\IndexNow\IndexNowManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \EduLazaro\IndexNow\Registration track(string $model, ?string $policy = null)
 * @method static \EduLazaro\IndexNow\Registration|null registrationFor(\Illuminate\Database\Eloquent\Model|string $model)
 * @method static array<int, \EduLazaro\IndexNow\Registration> registrationsFor(\Illuminate\Database\Eloquent\Model|string $model)
 * @method static array registrations()
 * @method static \EduLazaro\IndexNow\IndexNowManager source(\EduLazaro\IndexNow\Contracts\Source $source)
 * @method static \EduLazaro\IndexNow\IndexNowManager sitemap(string $url)
 * @method static \EduLazaro\IndexNow\IndexNowManager larablogUrls(\Closure $resolver)
 * @method static array<int, \EduLazaro\IndexNow\Contracts\Source> sources()
 * @method static void submit(string|array $urls)
 * @method static array submitNow(string|array $urls, bool $force = false)
 * @method static void submitModel(\Illuminate\Database\Eloquent\Model $model)
 * @method static int flush()
 * @method static array flushNow()
 * @method static \EduLazaro\IndexNow\SubmissionResult sendBatch(string $host, array $urls)
 * @method static mixed withoutSubmissions(\Closure $callback)
 * @method static bool paused()
 * @method static bool enabled()
 * @method static \EduLazaro\IndexNow\Submitters\FakeSubmitter fake()
 * @method static \EduLazaro\IndexNow\KeyRepository keys()
 * @method static \EduLazaro\IndexNow\Support\UrlBuffer buffer()
 *
 * @see \EduLazaro\IndexNow\IndexNowManager
 */
class IndexNow extends Facade
{
    /**
     * The container binding behind the facade.
     *
     * @return string
     */
    protected static function getFacadeAccessor(): string
    {
        return IndexNowManager::class;
    }
}
