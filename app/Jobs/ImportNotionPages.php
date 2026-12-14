<?php

namespace App\Jobs;

use App\Exceptions\ExternalApiException;
use App\Exceptions\NotionSyncYield;
use App\Models\SyncRun;
use App\Models\Wallpaper;
use App\Services\NotionClient;
use App\Services\NotionSyncTraversalBudget;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Throwable;

class ImportNotionPages implements ShouldQueue
{
    use Batchable, Queueable;

    public int $tries = 4;

    public int $timeout = 240;

    public array $backoff = [5, 15, 60];

    public function __construct(
        public readonly string $runId,
        public readonly array $candidates,
        public readonly ?int $offset = 0,
        public readonly ?int $generation = 0,
    ) {
        $this->onQueue('integrations');
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->runId.'-'.($this->generation ?? 0)))->releaseAfter(10)->expireAfter(300)];
    }

    public function handle(NotionClient $notion): void
    {
        $run = SyncRun::query()->findOrFail($this->runId);
        if (! in_array($run->status, ['queued', 'running'], true) || ($this->generation ?? 0) !== $run->notion_jobs) {
            return;
        }

        // A redelivered chunk resumes at the first outcome not yet committed.
        $offset = $this->offset ?? $run->processed;
        $budget = NotionSyncTraversalBudget::fromConfig($this->runId);
        $index = $run->processed - $offset;
        try {
            for (; $index < count($this->candidates); $index++) {
                $candidate = $this->candidates[$index];
                $body = null;
                $warning = null;
                if (! Wallpaper::query()->where('target_date', $candidate['target_date'])->exists()) {
                    try {
                        $body = $notion->getPageBody($candidate['page_id'], $budget);
                    } catch (NotionSyncYield) {
                        break;
                    } catch (ExternalApiException $exception) {
                        if ($exception->retryable || $exception->errorCode !== 'notion_block_traversal_limit') {
                            throw $exception;
                        }
                        $warning = "{$candidate['target_date']}（NotionページID {$candidate['page_id']}）は本文の読み取り上限を超えたため復元をスキップしました。本文を短くするか階層を浅くして、もう一度復元してください。";
                    }
                }

                $this->completeDate($candidate, $body, $warning);
            }

            $this->queueNextChunk(array_slice($this->candidates, $index));
        } catch (ExternalApiException $exception) {
            if ($exception->retryAfter !== null && $this->attempts() < $this->tries) {
                $this->release($exception->retryAfter);

                return;
            }
            if (! $exception->retryable) {
                $this->fail($exception);
            }

            throw $exception;
        }
    }

    private function completeDate(array $candidate, ?string $body, ?string $warning): void
    {
        DB::transaction(function () use ($candidate, $body, $warning): void {
            $run = SyncRun::query()->lockForUpdate()->findOrFail($this->runId, [
                'id', 'processed', 'warnings', 'skipped_invalid', 'skipped_existing', 'skipped_empty_body', 'imported',
            ]);
            if ($warning !== null) {
                $run->warnings = [...($run->warnings ?? []), $warning];
                $run->skipped_invalid++;
            } elseif ($body === null) {
                $run->skipped_existing++;
            } elseif ($body === '') {
                $run->skipped_empty_body++;
            } else {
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
                    $run->imported++;
                } catch (UniqueConstraintViolationException) {
                    $run->skipped_existing++;
                }
            }

            $run->processed++;
            $run->notion_traversal = null;
            $run->save();
        }, attempts: 3);
    }

    private function queueNextChunk(array $unfinished): void
    {
        DB::transaction(function () use ($unfinished): void {
            $run = SyncRun::query()->lockForUpdate()->findOrFail($this->runId);
            $pending = [...$unfinished, ...($run->notion_state ?? [])];
            if ($pending === []) {
                // Unlike a batch callback, enqueue failure here is retried by the worker.
                if ($run->notion_jobs > 0) {
                    FinalizeNotionSync::dispatch($this->runId);
                }

                return;
            }
            if ($run->notion_jobs >= max(1, (int) config('lucky.notion.max_sync_import_jobs'))) {
                throw new ExternalApiException('notion_sync_limit_exceeded');
            }

            $next = array_splice($pending, 0, max(1, (int) config('lucky.notion.max_job_candidates')));
            $run->update(['notion_state' => $pending ?: null, 'notion_jobs' => $run->notion_jobs + 1]);

            // Add at most one successor before the batch can become complete.
            $batch = $this->batch();
            if ($batch === null) {
                throw new ExternalApiException('notion_import_batch_failed');
            }
            $batch->add(new self($this->runId, $next, $run->processed, $run->notion_jobs));
        });
    }

    public function failed(?Throwable $exception): void
    {
        SyncRun::failRestore($this->runId, $exception, 'notion_import_batch_failed');
    }
}
