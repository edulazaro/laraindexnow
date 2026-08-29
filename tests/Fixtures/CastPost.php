<?php

namespace EduLazaro\IndexNow\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/**
 * The same table as Post, but with casts that hydrate objects.
 *
 * Post deliberately casts nothing, so it cannot show what happens to a
 * `datetime` or a `collection`: those hand back a fresh object for each state
 * of the record, and comparing them by identity would report a change on every
 * write.
 */
class CastPost extends Model
{
    protected $table = 'posts';

    protected $guarded = [];

    protected $casts = [
        'published_at' => 'datetime',
        'tags' => 'collection',
    ];

    public function url(): string
    {
        return 'https://example.com/blog/' . $this->slug;
    }
}
