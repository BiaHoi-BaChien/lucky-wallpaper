<?php

namespace App\Services;

use App\Exceptions\ExternalApiException;
use App\Models\SyncRun;
use App\Models\Wallpaper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class WallpaperImageRestoreService
{
    public function __construct(
        private readonly NotionClient $notion,
        private readonly ImageService $images,
    ) {}

    public function restore(Wallpaper $wallpaper): bool
    {
        if ($this->hasLocalImage($wallpaper)) {
            return false;
        }

        $this->ensureNoActiveProcesses($wallpaper);

        if (! $this->notion->isConfigured()) {
            throw ValidationException::withMessages([
                'restoreImage' => 'Notionから画像を復元するにはNOTION_TOKENの設定が必要です。',
            ]);
        }

        if ($wallpaper->notion_page_id === null || $wallpaper->notion_page_id === '') {
            $this->throwImageMissing();
        }
        if (! $wallpaper->canReadNotionImage()) {
            throw ValidationException::withMessages(['restoreImage' => ImageService::BACKUP_INTEGRITY_MESSAGE]);
        }

        $page = $this->notion->getWallpaperPage($wallpaper->notion_page_id, $wallpaper->target_date->toDateString());
        $url = $this->notion->wallpaperFileUrl($page);
        if ($url === null) {
            $this->throwImageMissing();
        }

        try {
            $bytes = $this->images->downloadNotionImage($url, $wallpaper->expectedNotionImageHash());
        } catch (ExternalApiException $exception) {
            if ($exception->errorCode === 'notion_image_http_404') {
                $this->throwImageMissing();
            }
            if ($exception->errorCode === 'notion_image_integrity_mismatch') {
                throw ValidationException::withMessages(['restoreImage' => ImageService::BACKUP_INTEGRITY_MESSAGE]);
            }
            throw $exception;
        }
        $stored = $this->images->normalizeAndStore($bytes);
        $downloadHash = hash('sha256', $bytes);

        try {
            $restored = DB::transaction(function () use ($wallpaper, $stored, $downloadHash): bool {
                $current = Wallpaper::query()->lockForUpdate()->findOrFail($wallpaper->id);
                if ($this->hasLocalImage($current)) {
                    return false;
                }
                $this->ensureNoActiveProcesses($current);
                $expected = $current->expectedNotionImageHash();
                if ($current->notion_page_id !== $wallpaper->notion_page_id || ! $current->canReadNotionImage()
                    || ($expected !== null && ! hash_equals($expected, $downloadHash))) {
                    throw ValidationException::withMessages(['restoreImage' => ImageService::BACKUP_INTEGRITY_MESSAGE]);
                }
                $current->update([
                    'image_disk' => $stored['disk'],
                    'image_path' => $stored['path'],
                    'image_mime' => $stored['mime'],
                    'image_bytes' => $stored['bytes'],
                    'image_sha256' => $stored['sha256'],
                    'notion_image_sha256' => $downloadHash,
                    'uses_imported_notion_image' => false,
                ]);

                return true;
            });
        } catch (Throwable $exception) {
            try {
                Storage::disk($stored['disk'])->delete($stored['path']);
            } catch (Throwable $cleanupException) {
                report($cleanupException);
            }

            throw $exception;
        }

        if (! $restored) {
            Storage::disk($stored['disk'])->delete($stored['path']);
        }

        return $restored;
    }

    private function hasLocalImage(Wallpaper $wallpaper): bool
    {
        return $wallpaper->image_disk !== null
            && $wallpaper->image_path !== null
            && Storage::disk($wallpaper->image_disk)->exists($wallpaper->image_path);
    }

    private function ensureNoActiveProcesses(Wallpaper $wallpaper): void
    {
        $hasActiveSyncRun = SyncRun::query()
            ->where('wallpaper_id', $wallpaper->getKey())
            ->whereIn('status', ['queued', 'running'])
            ->exists();

        if ($hasActiveSyncRun) {
            throw ValidationException::withMessages([
                'restoreImage' => '処理中の履歴は復元できません。処理完了後に再試行してください。',
            ]);
        }
    }

    private function throwImageMissing(): never
    {
        throw ValidationException::withMessages([
            'restoreImage' => 'Notionバックアップに画像ファイルがありません。',
        ]);
    }
}
