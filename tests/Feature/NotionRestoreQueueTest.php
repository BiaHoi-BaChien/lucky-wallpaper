<?php

namespace Tests\Feature;

use App\Jobs\ProcessNotionSync;
use App\Models\AppSetting;
use App\Models\SyncRun;
use App\Models\Wallpaper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotionRestoreQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database', 'lucky.notion.token' => 'test']);
        Http::preventStrayRequests();
    }

    private function start(array $fields = []): SyncRun
    {
        $run = SyncRun::query()->create(['type' => 'notion_import', ...$fields]);
        ProcessNotionSync::dispatch($run->id);

        return $run;
    }

    private function work(): void
    {
        $this->assertDatabaseCount('jobs', 1);
        $this->app['queue.worker']->runNextJob('database', 'integrations', new WorkerOptions(sleep: 0, maxTries: 3));
    }

    private function page(int $day): array
    {
        return [
            'id' => 'page-'.$day,
            'last_edited_time' => '2026-08-01T00:00:00Z',
            'properties' => [
                'Date' => ['date' => ['start' => sprintf('2026-08-%02d', $day)]],
                'Price' => ['number' => 0],
                'title' => ['title' => [['plain_text' => '記録']]],
            ],
        ];
    }

    private function body(string $text = '本文'): array
    {
        return ['results' => [['type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => $text]]]]]];
    }

    public function test_twenty_six_dates_are_imported_in_sequence_with_only_one_outstanding_job(): void
    {
        $latest = $this->page(1);
        $latest['id'] = 'newest';
        $latest['last_edited_time'] = '2026-08-02T00:00:00Z';
        Http::fake([
            '*/query*' => Http::sequence()
                ->push(['results' => array_map($this->page(...), range(1, 25)), 'has_more' => true, 'next_cursor' => 'next'])
                ->push(['results' => [$this->page(26), $latest]]),
            '*/data_sources/*' => Http::response(['properties' => []]),
            '*/blocks/*' => Http::response($this->body()),
        ]);
        $run = $this->start();
        $this->work();
        $this->assertSame(26, $run->refresh()->total);
        $this->assertArrayNotHasKey('notion_state', $run->toArray());
        $this->work();
        $this->assertSame(25, $run->refresh()->processed);
        $this->assertNull(AppSetting::read('notion_last_successful_sync_at'));
        $this->assertDatabaseHas('wallpapers', ['target_date' => '2026-08-01', 'notion_page_id' => 'newest']);
        $this->work();
        $this->assertSame(26, $run->refresh()->imported);
        $this->assertSame(2, $run->notion_jobs);
        $this->work();
        $this->assertSame('succeeded', $run->refresh()->status);
        $this->assertSame($run->started_at->toIso8601String(), AppSetting::read('notion_last_successful_sync_at'));
        $this->assertDatabaseCount('jobs', 0);
        $this->assertNull($run->notion_state);
        $this->assertCount(1, $run->warnings);
    }

    public function test_existing_dates_do_not_prevent_restore_of_the_one_missing_date(): void
    {
        foreach (range(1, 25) as $day) {
            Wallpaper::factory()->create(['target_date' => sprintf('2026-08-%02d', $day)]);
        }
        Http::fakeSequence()->push(['properties' => []])
            ->push(['results' => array_map($this->page(...), range(1, 26))])->push($this->body());
        $run = $this->start();
        $this->work();
        $this->work();
        $this->work();
        $this->assertSame('succeeded', $run->refresh()->status);
        $this->assertSame(26, $run->processed);
        $this->assertSame(25, $run->skipped_existing);
        $this->assertSame(1, $run->imported);
        $this->assertDatabaseHas('wallpapers', ['notion_page_id' => 'page-26']);
        Http::assertSentCount(3);
    }

    public static function retryLimits(): array
    {
        return ['within budget' => [3, 'succeeded'], 'budget spent on failed attempt' => [2, 'failed']];
    }

    #[DataProvider('retryLimits')]
    public function test_retry_after_partial_success_preserves_progress_and_request_charges(int $limit, string $status): void
    {
        config(['lucky.notion.max_sync_block_pages' => $limit]);
        Http::fakeSequence()->push(['properties' => []])
            ->push(['results' => [$this->page(1), $this->page(2)]])
            ->push($this->body())->push([], 503)->push($this->body());
        $run = $this->start();
        $this->work();
        $this->work();
        $this->assertSame(1, $run->refresh()->processed);
        $this->assertSame(2, $run->notion_pages);
        $this->assertNull(AppSetting::read('notion_last_successful_sync_at'));
        $this->travel(1)->minute();
        $this->work();
        if ($status === 'succeeded') {
            $this->work();
            $this->assertNotNull(AppSetting::read('notion_last_successful_sync_at'));
        } else {
            $this->assertNull(AppSetting::read('notion_last_successful_sync_at'));
            $this->assertSame('notion_sync_limit_exceeded', $run->refresh()->error_code);
            $this->assertFalse($run->retryable);
        }
        $this->assertSame($status, $run->refresh()->status);
        $this->assertSame(0, $run->skipped_existing);
        $this->assertSame($limit - 1, $run->processed);
        $this->assertSame($run->imported, $run->processed);
        $this->assertSame($limit, $run->notion_pages);
        $this->assertNull($run->notion_traversal);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertSentCount($limit + 2);
    }

    public function test_mid_body_yield_enqueues_only_the_unfinished_work_and_keeps_the_range_checkpoint(): void
    {
        config(['lucky.notion.max_job_block_pages' => 1]);
        $old = '2026-07-30T00:00:00+07:00';
        AppSetting::write('notion_last_successful_sync_at', $old);
        Http::fakeSequence()->push(['properties' => []])
            ->push(['results' => [$this->page(1), $this->page(2)]])
            ->push($this->body('前半') + ['has_more' => true, 'next_cursor' => 'second'])
            ->push($this->body('後半'));
        $run = $this->start(['date_from' => '2026-08-01', 'date_to' => '2026-08-01']);
        $this->work();
        $this->work();
        $this->assertSame(0, $run->refresh()->processed);
        $this->assertNotNull($run->notion_traversal);
        $this->assertDatabaseCount('wallpapers', 0);
        $this->work();
        $this->work();
        $this->assertSame('succeeded', $run->refresh()->status);
        $this->assertSame(1, $run->processed);
        $this->assertNull($run->notion_traversal);
        $this->assertNull($run->checkpoint_at);
        $this->assertSame($old, AppSetting::read('notion_last_successful_sync_at'));
        $this->assertDatabaseHas('wallpapers', ['overview' => "前半\n後半"]);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'start_cursor=second'));
        Http::assertSentCount(4);
    }

    public function test_six_hundred_body_reads_are_split_across_six_bounded_jobs(): void
    {
        Http::fake([
            '*/query*' => Http::response(['results' => array_map($this->page(...), range(1, 6))]),
            '*/data_sources/*' => Http::response(['properties' => []]),
            '*/blocks/*' => function (Request $request) {
                $cursor = (int) ($request['start_cursor'] ?? 0);

                return Http::response($this->body((string) $cursor) + [
                    'has_more' => $cursor < 99, 'next_cursor' => (string) ($cursor + 1),
                ]);
            },
        ]);
        $run = $this->start();
        $this->work();
        foreach (range(1, 6) as $chunk) {
            $this->work();
            $this->assertSame(100 * $chunk, $run->refresh()->notion_pages);
            $this->assertSame($chunk, $run->imported);
            $this->assertNull(AppSetting::read('notion_last_successful_sync_at'));
        }
        $this->work();
        $this->assertSame('succeeded', $run->refresh()->status);
        $this->assertSame(6, $run->notion_jobs);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas('wallpapers', ['notion_page_id' => 'page-6', 'overview' => implode("\n", range(0, 99))]);
        Http::assertSentCount(602);
    }

    public function test_rate_limited_query_resumes_at_the_cursor_without_losing_earlier_dates(): void
    {
        config(['lucky.notion.max_sync_query_pages' => 3]);
        $cursors = [];
        Http::fake(function (Request $request) use (&$cursors) {
            if ($request->method() === 'POST') {
                $cursors[] = $request['start_cursor'] ?? null;

                return match (count($cursors)) {
                    1 => Http::response(['results' => [$this->page(1)], 'has_more' => true, 'next_cursor' => 'second']),
                    2 => Http::response([], 429, ['Retry-After' => '45']),
                    3 => Http::response(['results' => [$this->page(2)]]),
                };
            }

            return Http::response(str_contains($request->url(), '/blocks/') ? $this->body() : ['properties' => []]);
        });
        $run = $this->start();
        $this->freezeTime();
        $this->work();
        $this->assertSame(now()->addSeconds(45)->timestamp, DB::table('jobs')->value('available_at'));
        $this->travel(45)->seconds();
        $this->work();
        $this->assertSame([null, 'second', 'second'], $cursors);
        $this->work();
        $this->work();
        $this->assertSame('succeeded', $run->refresh()->status);
        $this->assertSame(3, $run->notion_queries);
        $this->assertSame(2, $run->imported);
    }

    public function test_query_retry_cannot_refund_the_failed_request(): void
    {
        config(['lucky.notion.max_sync_query_pages' => 2]);
        Http::fake([
            '*/query*' => Http::sequence()->push(['results' => [$this->page(1)], 'has_more' => true, 'next_cursor' => 'next'])
                ->push([], 503),
            '*/data_sources/*' => Http::response(['properties' => []]),
        ]);
        $run = $this->start();
        $this->work();
        $started = $run->refresh()->started_at;
        $this->travel(1)->minute();
        $this->work();
        $this->assertSame('failed', $run->refresh()->status);
        $this->assertTrue($started->equalTo($run->started_at));
        $this->assertSame(2, $run->notion_queries);
        $this->assertSame('notion_sync_limit_exceeded', $run->error_code);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertNull(AppSetting::read('notion_last_successful_sync_at'));
        Http::assertSentCount(3);
    }

    public function test_job_limit_fails_without_checkpointing_or_queueing_further_work(): void
    {
        config(['lucky.notion.max_job_candidates' => 1, 'lucky.notion.max_sync_import_jobs' => 1]);
        Http::fakeSequence()->push(['properties' => []])
            ->push(['results' => [$this->page(1), $this->page(2)]])->push($this->body());
        $run = $this->start();
        $this->work();
        $this->work();
        $this->assertSame('failed', $run->refresh()->status);
        $this->assertSame('notion_sync_limit_exceeded', $run->error_code);
        $this->assertSame(1, $run->processed);
        $this->assertNull($run->notion_state);
        $this->assertNull(AppSetting::read('notion_last_successful_sync_at'));
        $this->assertSame(0, DB::table('jobs')->count());
        Http::assertSentCount(3);
    }
}
