<?php

namespace EduLazaro\IndexNow\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $host
 * @property array $urls
 * @property int $url_count
 * @property int|null $status
 * @property bool $successful
 * @property bool $skipped
 * @property string $message
 */
class Submission extends Model
{
    const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = [
        'urls' => 'array',
        'url_count' => 'integer',
        'status' => 'integer',
        'successful' => 'boolean',
        'skipped' => 'boolean',
        'created_at' => 'datetime',
    ];

    public function getTable(): string
    {
        return config('indexnow.table', 'indexnow_submissions');
    }

    public function scopeFailed($query)
    {
        return $query->where('successful', false)->where('skipped', false);
    }

    public function scopeForHost($query, string $host)
    {
        return $query->where('host', $host);
    }
}
