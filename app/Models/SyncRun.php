<?php

namespace App\Models;

use App\Exceptions\ExternalApiException;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * @property string $id
 * @property string $type
 * @property string $status
 * @property Carbon|null $started_at
 * @property array<int, string>|null $warnings
 * @property string|null $date_from
 * @property string|null $date_to
 * @property array|null $notion_state
 * @property array|null $notion_traversal
 * @property int $notion_queries
 * @property int $notion_jobs
 * @property int $notion_pages
 * @property int $notion_blocks
 * @property int $notion_bytes
 */
class SyncRun extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = [
        'notion_state', 'notion_traversal', 'notion_queries', 'notion_jobs',
        'notion_pages', 'notion_blocks', 'notion_bytes',
    ];

    public $incrementing = false;

    protected $keyType = 'string';

    public static function failRestore(string $id, ?Throwable $exception, string $fallback): void
    {
        static::query()->whereKey($id)->whereIn('status', ['queued', 'running'])->update([
            'status' => 'failed',
            'retryable' => $exception instanceof ExternalApiException ? $exception->retryable : true,
            'error_code' => $exception instanceof ExternalApiException ? $exception->errorCode : $fallback,
            'notion_state' => null,
            'notion_traversal' => null,
            'finished_at' => now(),
        ]);
    }

    protected function casts(): array
    {
        return [
            'warnings' => 'array',
            'notion_state' => 'array',
            'notion_traversal' => 'array',
            'retryable' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'checkpoint_at' => 'datetime',
        ];
    }
}
