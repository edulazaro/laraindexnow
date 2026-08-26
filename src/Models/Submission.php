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

    /**
     * The configured table name.
     *
     * @return string
     */
    public function getTable(): string
    {
        return config('indexnow.table', 'indexnow_submissions');
    }

    /**
     * Only genuine failures, with skipped submissions excluded.
     *
     * @param mixed $query
     * @return mixed
     */
    public function scopeFailed($query)
    {
        return $query->where('successful', false)->where('skipped', false);
    }

    /**
     * Only submissions made for one host.
     *
     * @param mixed $query
     * @param string $host
     * @return mixed
     */
    public function scopeForHost($query, string $host)
    {
        return $query->where('host', $host);
    }
}
