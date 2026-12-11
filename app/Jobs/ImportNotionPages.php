<?php

namespace App\Jobs;

use App\Exceptions\ExternalApiException;
use App\Models\SyncRun;
use App\Models\Wallpaper;
use App\Services\NotionClient;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class ImportNotionPages implements ShouldQueue
{
    use Batchable, Queueable;

    public int $tries = 4;

    public int $timeout = 240;

    public function __construct(public readonly string $runId, public readonly array $candidates)
    {
        $this->onQueue('integrations');
    }

    public function handle(NotionClient $notion): void
    {
        $previousWarnings = SyncRun::query()->findOrFail($this->runId)->warnings ?? [];
        foreach ($this->candidates as $candidate) {
            $warning = "{$candidate['target_date']}（NotionページID {$candidate['page_id']}）は本文の読み取り上限を超えたため復元をスキップしました。本文を短くするか階層を浅くして、もう一度復元してください。";
            if (in_array($warning, $previousWarnings, true)) {
                continue;
            }
            if (Wallpaper::query()->where('target_date', $candidate['target_date'])->exists()) {
                SyncRun::query()->whereKey($this->runId)->increment('skipped_existing');
                SyncRun::query()->whereKey($this->runId)->increment('processed');

                continue;
            }

            try {
                $body = $notion->getPageBody($candidate['page_id']);
            } catch (ExternalApiException $exception) {
                if (! $exception->retryable && $exception->errorCode === 'notion_block_traversal_limit') {
                    $this->recordTraversalLimit($warning);

                    continue;
                }
                if (! $exception->retryable) {
                    $this->fail($exception);
                }

                throw $exception;
            }
            if ($body === '') {
                SyncRun::query()->whereKey($this->runId)->increment('skipped_empty_body');
                SyncRun::query()->whereKey($this->runId)->increment('processed');

                continue;
            }

            try {
                Wallpaper::query()->create([
                    'target_date' => $candidate['target_date'],
                    'title' => $candidate['title'],
                    'conclusion' => $candidate['title'],
                    'overview' => $body,
                    'composition' => $body,
                    'prize_vnd' => $candidate['price_vnd'],
                    'source' => 'notion',
                    'uses_imported_notion_image' => true,
                    'notion_page_id' => $candidate['page_id'],
                    'state' => 'imported',
                ]);
                SyncRun::query()->whereKey($this->runId)->increment('imported');
            } catch (UniqueConstraintViolationException) {
                SyncRun::query()->whereKey($this->runId)->increment('skipped_existing');
            }
            SyncRun::query()->whereKey($this->runId)->increment('processed');
        }
    }

    private function recordTraversalLimit(string $warning): void
    {
        DB::transaction(function () use ($warning): void {
            $run = SyncRun::query()->lockForUpdate()->findOrFail($this->runId);
            $warnings = $run->warnings ?? [];
            if (in_array($warning, $warnings, true)) {
                return;
            }

            $warnings[] = $warning;
            $run->update([
                'warnings' => $warnings,
                'skipped_invalid' => $run->skipped_invalid + 1,
                'processed' => $run->processed + 1,
            ]);
        }, attempts: 3);
    }

    public function failed(?Throwable $exception): void
    {
        SyncRun::query()->whereKey($this->runId)->update([
            'status' => 'failed',
            'retryable' => $exception instanceof ExternalApiException ? $exception->retryable : true,
            'error_code' => $exception instanceof ExternalApiException ? $exception->errorCode : 'notion_import_batch_failed',
            'finished_at' => now(),
        ]);
    }
}
