<?php

namespace App\Jobs;

use App\Exceptions\ExternalApiException;
use App\Models\SyncRun;
use App\Models\Wallpaper;
use App\Services\ImageService;
use App\Services\NotionClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Throwable;

class SyncWallpaperResultToNotion implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 600;

    public function __construct(public readonly int $wallpaperId, public readonly string $runId)
    {
        $this->onQueue('integrations');
    }

    public function handle(NotionClient $notion, ImageService $images): void
    {
        $run = SyncRun::query()->findOrFail($this->runId);
        $run->update(['status' => 'running', 'started_at' => now(), 'retryable' => false, 'error_code' => null]);
        $wallpaper = Wallpaper::query()->findOrFail($this->wallpaperId);
        $targetDate = $wallpaper->target_date->format('Y-m-d');

        $pageId = $wallpaper->notion_page_id;
        if ($pageId === null) {
            $matches = $notion->findPagesByDate($targetDate);
            if (count($matches) > 1) {
                throw new ExternalApiException('notion_duplicate_date', false);
            }
            if ($matches === []) {
                $pageId = $notion->createWallpaperPage([
                    'target_date' => $targetDate,
                    'title' => (string) $wallpaper->title,
                    'price_vnd' => (int) $wallpaper->prize_vnd,
                    'body' => $wallpaper->compositionDetails(),
                ]);
            } else {
                $pageId = (string) $matches[0]['id'];
            }
        }

        $notion->getWallpaperPage($pageId, $targetDate);
        if ($wallpaper->notion_page_id === null) {
            $wallpaper->update(['notion_page_id' => $pageId]);
        }
        $fileUploadId = null;
        $fileName = null;
        $hadLocalImage = $wallpaper->image_path !== null;
        $archiveHash = $wallpaper->notion_image_sha256;
        if ($hadLocalImage) {
            $disk = Storage::disk((string) $wallpaper->image_disk);
            if ($disk->exists($wallpaper->image_path)) {
                $localBytes = $disk->get($wallpaper->image_path);
                if (! is_string($localBytes)
                    || ($wallpaper->image_sha256 !== null && ! hash_equals($wallpaper->image_sha256, hash('sha256', $localBytes)))) {
                    throw new ExternalApiException('local_backup_image_integrity_failed');
                }
                $bytes = $images->fitForNotion($localBytes);
                $archiveHash = hash('sha256', $bytes);
                $fileName = basename($wallpaper->image_path);
                $fileUploadId = $notion->uploadFile($bytes, $fileName);
            } elseif ($archiveHash === null) {
                throw new ExternalApiException('local_backup_image_missing');
            }
        }

        $notion->updateResult($pageId, $targetDate, (int) $wallpaper->prize_vnd, $fileUploadId, $fileName);
        $verifiedPage = $notion->getWallpaperPage($pageId, $targetDate);
        $verified = $notion->parseCandidate($verifiedPage);
        if ($verified['target_date'] !== $targetDate || $verified['price_vnd'] !== (int) $wallpaper->prize_vnd) {
            throw new ExternalApiException('notion_verification_failed', true);
        }
        if ($hadLocalImage) {
            $url = $notion->wallpaperFileUrl($verifiedPage);
            if ($url === null || $archiveHash === null) {
                throw new ExternalApiException('notion_file_verification_failed', true);
            }
            $images->downloadNotionImage($url, $archiveHash);
            // Commit the verified upload digest before unlinking so a retry can finish an interrupted archive.
            $wallpaper->update(['notion_image_sha256' => $archiveHash]);
        }

        $deleteLocalImage = $hadLocalImage && (bool) config('lucky.image.delete_after_notion_backup');
        if ($deleteLocalImage && ! Storage::disk((string) $wallpaper->image_disk)->delete((string) $wallpaper->image_path)) {
            throw new ExternalApiException('local_backup_image_delete_failed', true);
        }

        $wallpaper->update([
            'image_disk' => $deleteLocalImage ? null : $wallpaper->image_disk,
            'image_path' => $deleteLocalImage ? null : $wallpaper->image_path,
            'image_bytes' => $deleteLocalImage ? null : $wallpaper->image_bytes,
            'state' => $deleteLocalImage ? 'archived' : 'result_synced',
            'result_synced_at' => now(),
        ]);
        $run->update([
            'status' => 'succeeded',
            'total' => 1,
            'processed' => 1,
            'imported' => 1,
            'finished_at' => now(),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        SyncRun::query()->whereKey($this->runId)->update([
            'status' => 'failed',
            'retryable' => $exception instanceof ExternalApiException ? $exception->retryable : true,
            'error_code' => $exception instanceof ExternalApiException ? $exception->errorCode : 'notion_result_sync_failed',
            'finished_at' => now(),
        ]);
    }
}
