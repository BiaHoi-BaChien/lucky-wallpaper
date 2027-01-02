<?php

namespace App\Models;

use App\Services\KigakuPolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $type
 * @property string $model
 * @property string $status
 * @property array|null $generation_preview
 */
class ApiRun extends Model
{
    use HasUuids;

    public const WALLPAPER_GENERATION = 'wallpaper_generation';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'retryable' => 'boolean',
            'generation_preview' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public static function generationPreview(array $kigaku, ?array $composition = null): array
    {
        return [
            'direction' => KigakuPolicy::GROUPS[KigakuPolicy::group($kigaku)],
            'board' => KigakuPolicy::BOARDS[$kigaku['selected_board'] ?? ''] ?? null,
            'star' => KigakuPolicy::STARS[$kigaku['direction_star'] ?? 0] ?? null,
            'subject_position' => $kigaku['subject_position'],
            'fallback_reason' => $kigaku['fallback_reason'],
            'motif_candidates' => KigakuPolicy::MOTIFS[$kigaku['direction_star'] ?? 6]['motifs'],
            // Only a bounded preview of the validated design is needed for polling.
            'design' => $composition === null ? null : [
                'motifs' => array_values(array_unique(array_column($kigaku['motifs'], 'motif'))),
                'title' => $composition['title'],
                'art_style' => $composition['art_style'],
                'overview' => Str::limit($composition['overview'], 600, '…'),
                'composition' => Str::limit($composition['composition'], 600, '…'),
                'color_wu_xing' => Str::limit($composition['color_wu_xing'], 600, '…'),
            ],
        ];
    }

    public function operation(): array
    {
        return [
            ...$this->only(['id', 'type', 'status', 'error_code', 'retryable', 'generation_preview']),
            'wallpaper_id' => $this->subject_type === (new Wallpaper)->getMorphClass() ? $this->subject_id : null,
        ];
    }

    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
