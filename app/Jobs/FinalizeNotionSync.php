<?php

namespace App\Jobs;

use App\Models\AppSetting;
use App\Models\SyncRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class FinalizeNotionSync implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $runId)
    {
        $this->onQueue('integrations');
    }

    public function handle(): void
    {
        DB::transaction(function (): void {
            $run = SyncRun::query()->lockForUpdate()->findOrFail($this->runId);
            if ($run->status !== 'running' || $run->processed !== $run->total
                || $run->notion_state !== null || $run->notion_traversal !== null) {
                return;
            }

            // An explicitly selected range cannot establish a global incremental checkpoint.
            $checkpoint = $run->date_from === null ? $run->started_at : null;
            if ($checkpoint !== null) {
                AppSetting::write('notion_last_successful_sync_at', $checkpoint->toIso8601String());
            }
            $run->update([
                'status' => 'succeeded',
                'checkpoint_at' => $checkpoint,
                'finished_at' => now(),
                'retryable' => false,
            ]);
        });
    }

    public function failed(?Throwable $exception): void
    {
        SyncRun::failRestore($this->runId, $exception, 'notion_sync_failed');
    }
}
