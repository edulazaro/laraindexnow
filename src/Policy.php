<?php

namespace EduLazaro\IndexNow;

use Illuminate\Database\Eloquent\Model;

/**
 * The class based alternative to declaring a model inline:
 *
 *     IndexNow::track(Post::class, PostIndexNow::class);
 *
 * Only url() is required.
 */
abstract class Policy
{
    /**
     * The canonical URL of this record, or null when it has none and should
     * never be submitted.
     *
     * @param Model $model
     * @return string|null
     */
    abstract public function url(Model $model): ?string;

    /**
     * Whether this record belongs in a search index right now.
     *
     * @param Model $model
     * @return bool
     */
    public function when(Model $model): bool
    {
        return true;
    }

    /**
     * Attributes whose change does not count as a content change.
     *
     * @return list<string>
     */
    public function ignoring(): array
    {
        return [];
    }

    /**
     * Other URLs left out of date by writing this record. Meant for pages the
     * record appears on, not for pagination.
     *
     * @param Model $model
     * @return list<string>
     */
    public function affects(Model $model): array
    {
        return [];
    }
}
