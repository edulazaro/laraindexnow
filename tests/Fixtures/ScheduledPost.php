<?php

namespace EduLazaro\IndexNow\Tests\Fixtures;

/**
 * A post whose dates are cast, as most applications declare them.
 */
class ScheduledPost extends Post
{
    protected $casts = [
        'published_at' => 'datetime',
        'content_updated_at' => 'datetime',
    ];
}
