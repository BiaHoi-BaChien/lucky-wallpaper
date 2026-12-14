<?php

namespace App\Jobs;

use App\Exceptions\ExternalApiException;
use App\Models\AppSetting;
use App\Models\SyncRun;
use App\Models\Wallpaper;
use App\Services\NotionClient;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

class ProcessNotionSync implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 240;

    public array $backoff = [5, 15];

    public function __construct(public readonly string $runId)
    {
        $this->onQueue('integrations');
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->runId))->releaseAfter(10)->expireAfter(300)];
    }

    public function handle(NotionClient $notion): void
    {
        $run = SyncRun::query()->findOrFail($this->runId);
        if (! in_array($run->status, ['queued', 'running'], true) || $run->notion_jobs > 0) {
            return;
        }

        $run->update(['status' => 'running', 'started_at' => $run->started_at ?? now()]);
        $editedAfter = AppSetting::read('notion_last_successful_sync_at');
        if ($editedAfter !== null) {
            $editedAfter = CarbonImmutable::parse($editedAfter)->subMinute()->toIso8601String();
        }

        // Only completed query pages advance the cursor. Failed requests still spend a query.
        $scan = $run->notion_state ?? [];
        $candidates = $scan['candidates'] ?? [];
        $duplicates = $scan['duplicates'] ?? [];
        $invalid = $scan['invalid'] ?? 0;
        $cursors = $scan['cursors'] ?? [];
        $cursor = $cursors === [] ? null : end($cursors);
        $maxQueries = max(1, (int) config('lucky.notion.max_sync_query_pages'));
        $maxCandidates = max(1, (int) config('lucky.notion.max_sync_candidates'));

        while (true) {
            if ($run->notion_queries >= $maxQueries) {
                $this->failed(new ExternalApiException('notion_sync_limit_exceeded'));

                return;
            }
            $run->increment('notion_queries');
            try {
                $page = $run->date_from !== null && $run->date_to !== null
                    ? $notion->queryRestoreRange($cursor, $run->date_from, $run->date_to)
                    : $notion->queryDataSource($cursor, $editedAfter);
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

            foreach ($page['results'] ?? [] as $notionPage) {
                $candidate = $notion->parseCandidate($notionPage);
                if (Validator::make($candidate, [
                    'page_id' => ['required', 'string', 'max:255'],
                    'target_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
                    'price_vnd' => ['required', 'integer', 'min:0'],
                    'title' => ['required', 'string', 'max:255'],
                    'last_edited_time' => ['string', 'max:64'],
                ])->fails()) {
                    $invalid++;

                    continue;
                }

                $date = $candidate['target_date'];
                if ($run->date_from !== null && ($date < $run->date_from || $date > $run->date_to)) {
                    continue;
                }
                if (isset($candidates[$date])) {
                    $duplicates[$date] = true;
                } elseif (count($candidates) >= $maxCandidates) {
                    $this->failed(new ExternalApiException('notion_sync_limit_exceeded'));

                    return;
                }
                if (! isset($candidates[$date]) || $candidate['last_edited_time'] > $candidates[$date]['last_edited_time']) {
                    $candidates[$date] = $candidate;
                }
            }

            if (($page['has_more'] ?? false) !== true) {
                break;
            }
            $cursor = $page['next_cursor'] ?? null;
            if (! is_string($cursor) || trim($cursor) === '' || strlen($cursor) > 2048 || in_array($cursor, $cursors, true)) {
                $this->failed(new ExternalApiException('notion_sync_limit_exceeded'));

                return;
            }
            $cursors[] = $cursor;
            $run->update(['notion_state' => compact('candidates', 'duplicates', 'invalid', 'cursors')]);
        }

        // Resolve duplicates across the entire bounded scan before exposing any date to the importer.
        $total = count($candidates);
        $warnings = [];
        foreach (array_keys($duplicates) as $date) {
            $warnings[] = "{$date}: Notionに同日候補が複数あるため、最終更新が最新のページを採用しました。";
        }
        foreach (Wallpaper::query()->whereIn('target_date', array_keys($candidates))->pluck('target_date') as $date) {
            unset($candidates[substr((string) $date, 0, 10)]);
        }

        $remaining = array_values($candidates);
        $existing = $total - count($remaining);
        $first = array_splice($remaining, 0, max(1, (int) config('lucky.notion.max_job_candidates')));
        $runId = $this->runId;

        // Persist the handoff and enqueue on the same database connection.
        DB::transaction(static function () use ($run, $runId, $total, $existing, $invalid, $warnings, $first, $remaining): void {
            $run->update([
                'total' => $total,
                'processed' => $existing,
                'skipped_existing' => $existing,
                'skipped_invalid' => $invalid,
                'warnings' => $warnings,
                'notion_jobs' => $first === [] ? 0 : 1,
                'notion_state' => $remaining ?: null,
            ]);

            if ($first === []) {
                FinalizeNotionSync::dispatch($runId);

                return;
            }

            Bus::batch([new ImportNotionPages($runId, $first, $existing, 1)])
                ->name('notion-sync-'.$runId)
                ->onQueue('integrations')
                ->dispatch();
        });
    }

    public function failed(?Throwable $exception): void
    {
        SyncRun::failRestore($this->runId, $exception, 'notion_sync_failed');
    }
}
