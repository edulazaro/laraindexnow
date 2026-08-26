<?php

namespace EduLazaro\IndexNow\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Post extends Model
{
    use SoftDeletes;

    protected $table = 'posts';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function url(): string
    {
        return 'https://example.com/blog/' . $this->slug;
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }
}
