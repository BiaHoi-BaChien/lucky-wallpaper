<?php

namespace App\Services;

use App\Exceptions\ExternalApiException;
use App\Exceptions\NotionSyncYield;
use App\Models\SyncRun;

final class NotionSyncTraversalBudget
{
    private int $jobPages = 0;

    private readonly float $deadline;

    public static function fromConfig(?string $runId = null): self
    {
        return new self(
            $runId === null ? new SyncRun : SyncRun::query()->findOrFail($runId, [
                'id', 'notion_blocks', 'notion_pages', 'notion_bytes', 'notion_traversal',
            ]),
        );
    }

    private function __construct(private readonly SyncRun $run)
    {
        $this->deadline = hrtime(true) / 1e9 + max(1, (int) config('lucky.notion.job_seconds'));
    }

    public function resume(string $pageId): ?array
    {
        $state = $this->run->notion_traversal;

        return ($state['page_id'] ?? null) === $pageId ? $state : null;
    }

    public function suspend(array $state): void
    {
        if ($this->run->exists) {
            $this->run->update(['notion_traversal' => $state]);
        }
    }

    public function consumePage(): void
    {
        if ($this->run->notion_pages >= max(1, (int) config('lucky.notion.max_sync_block_pages'))) {
            throw new ExternalApiException('notion_sync_limit_exceeded');
        }
        if ($this->run->exists && ($this->jobPages >= max(1, (int) config('lucky.notion.max_job_block_pages'))
            || hrtime(true) / 1e9 >= $this->deadline)) {
            throw new NotionSyncYield;
        }

        // Charge before HTTP so a timeout or retry cannot refund a request.
        $this->jobPages++;
        $this->run->notion_pages = (int) $this->run->notion_pages + 1;
        if ($this->run->exists) {
            $this->run->save();
        }
    }

    public function consumeContent(int $blocks, int $bytes): void
    {
        $this->run->notion_blocks = (int) $this->run->notion_blocks + $blocks;
        $this->run->notion_bytes = (int) $this->run->notion_bytes + $bytes;
        if ($this->run->notion_blocks > max(1, (int) config('lucky.notion.max_sync_blocks'))
            || $this->run->notion_bytes > max(1, (int) config('lucky.notion.max_sync_body_bytes'))) {
            throw new ExternalApiException('notion_sync_limit_exceeded');
        }
        if ($this->run->exists) {
            $this->run->save();
        }
    }
}
