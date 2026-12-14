<?php

namespace Tests\Feature;

use App\Exceptions\ExternalApiException;
use App\Jobs\ImportNotionPages;
use App\Jobs\ProcessNotionSync;
use App\Models\AppSetting;
use App\Models\SyncRun;
use App\Models\Wallpaper;
use App\Services\NotionClient;
use App\Services\NotionSyncTraversalBudget;
use Illuminate\Bus\PendingBatch;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotionClientTest extends TestCase
{
    use RefreshDatabase;

    public function test_price_zero_is_valid_and_missing_required_properties_are_detectable(): void
    {
        $candidate = app(NotionClient::class)->parseCandidate([
            'id' => 'page-id',
            'last_edited_time' => '2026-07-29T00:00:00.000Z',
            'properties' => [
                'Date' => ['date' => ['start' => '2026-07-28']],
                'Price' => ['number' => 0],
                'title' => ['title' => [['plain_text' => '金色の滝']]],
            ],
        ]);

        $this->assertSame(0, $candidate['price_vnd']);
        $this->assertSame('金色の滝', $candidate['title']);
        $this->assertSame('2026-07-28', $candidate['target_date']);
    }

    public function test_normal_page_fetch_keeps_its_retry_budget_after_an_image_availability_check(): void
    {
        config(['lucky.notion.token' => 'test']);
        Http::preventStrayRequests();
        $page = $this->notionPage('page-id', '2026-10-21T00:00:00.000Z');
        $timeouts = [];
        Http::fake([
            'api.notion.com/v1/pages/page-id' => function (Request $request, array $options) use ($page, &$timeouts) {
                $timeouts[] = $options['timeout'];

                return count($timeouts) < 3 ? Http::response([], 503) : Http::response($page);
            },
        ]);
        $notion = app(NotionClient::class);

        $this->assertFalse($notion->hasWallpaperImage('page-id', '2026-10-21'));
        Http::assertSentCount(1);
        $this->assertSame($page, $notion->getPage('page-id'));
        $this->assertSame([3, 60, 60], $timeouts);
        Http::assertSentCount(3);
    }

    public function test_block_body_paginates_and_empty_body_remains_empty(): void
    {
        config(['lucky.notion.token' => 'test']);
        Http::fake([
            'api.notion.com/v1/blocks/page-empty/children*' => Http::response([
                'results' => [],
                'has_more' => false,
                'next_cursor' => null,
            ]),
            'api.notion.com/v1/blocks/page-text/children*' => Http::response([
                'results' => [[
                    'id' => 'block',
                    'type' => 'paragraph',
                    'has_children' => false,
                    'paragraph' => ['rich_text' => [['plain_text' => '詳細本文']]],
                ]],
                'has_more' => false,
                'next_cursor' => null,
            ]),
        ]);

        $this->assertSame('', app(NotionClient::class)->getPageBody('page-empty'));
        $this->assertSame('詳細本文', app(NotionClient::class)->getPageBody('page-text'));
    }

    public function test_block_body_rejects_children_beyond_the_depth_limit(): void
    {
        config([
            'lucky.notion.token' => 'test',
            'lucky.notion.max_block_depth' => 0,
        ]);
        Http::fake([
            'api.notion.com/v1/blocks/page/children*' => Http::response([
                'results' => [[
                    'id' => 'child',
                    'type' => 'paragraph',
                    'has_children' => true,
                    'paragraph' => ['rich_text' => [['plain_text' => '親']]],
                ]],
                'has_more' => false,
                'next_cursor' => null,
            ]),
            'api.notion.com/v1/blocks/child/children*' => Http::response([
                'results' => [],
                'has_more' => false,
                'next_cursor' => null,
            ]),
        ]);

        $this->expectException(ExternalApiException::class);

        app(NotionClient::class)->getPageBody('page');
    }

    public function test_block_body_rejects_more_than_the_total_block_limit(): void
    {
        config([
            'lucky.notion.token' => 'test',
            'lucky.notion.max_blocks' => 1,
        ]);
        Http::fake([
            'api.notion.com/v1/blocks/page/children*' => Http::response([
                'results' => [
                    [
                        'id' => 'first',
                        'type' => 'paragraph',
                        'has_children' => false,
                        'paragraph' => ['rich_text' => [['plain_text' => '一']]],
                    ],
                    [
                        'id' => 'second',
                        'type' => 'paragraph',
                        'has_children' => false,
                        'paragraph' => ['rich_text' => [['plain_text' => '二']]],
                    ],
                ],
                'has_more' => false,
                'next_cursor' => null,
            ]),
        ]);

        $this->expectException(ExternalApiException::class);

        app(NotionClient::class)->getPageBody('page');
    }

    public function test_block_body_rejects_more_than_the_api_page_limit(): void
    {
        config([
            'lucky.notion.token' => 'test',
            'lucky.notion.max_block_pages' => 1,
        ]);
        Http::fake([
            'api.notion.com/v1/blocks/page/children*' => Http::sequence()
                ->push([
                    'results' => [],
                    'has_more' => true,
                    'next_cursor' => 'next',
                ])
                ->push([
                    'results' => [],
                    'has_more' => false,
                    'next_cursor' => null,
                ]),
        ]);

        $this->expectException(ExternalApiException::class);

        app(NotionClient::class)->getPageBody('page');
    }

    public function test_block_body_rejects_text_over_the_byte_limit(): void
    {
        config([
            'lucky.notion.token' => 'test',
            'lucky.notion.max_page_body_bytes' => 3,
        ]);
        Http::fake([
            'api.notion.com/v1/blocks/page/children*' => Http::response([
                'results' => [[
                    'id' => 'block',
                    'type' => 'paragraph',
                    'has_children' => false,
                    'paragraph' => ['rich_text' => [['plain_text' => '1234']]],
                ]],
                'has_more' => false,
                'next_cursor' => null,
            ]),
        ]);

        $this->expectException(ExternalApiException::class);

        app(NotionClient::class)->getPageBody('page');
    }

    public function test_sync_traversal_budget_is_shared_across_page_bodies(): void
    {
        config([
            'lucky.notion.token' => 'test',
            'lucky.notion.max_sync_block_pages' => 1,
        ]);
        Http::fake([
            'api.notion.com/v1/blocks/page-one/children*' => Http::response([
                'results' => [[
                    'id' => 'block',
                    'type' => 'paragraph',
                    'has_children' => false,
                    'paragraph' => ['rich_text' => [['plain_text' => '本文']]],
                ]],
                'has_more' => false,
                'next_cursor' => null,
            ]),
            'api.notion.com/v1/blocks/page-two/children*' => Http::response([
                'results' => [],
                'has_more' => false,
                'next_cursor' => null,
            ]),
        ]);
        $notion = app(NotionClient::class);
        $budget = NotionSyncTraversalBudget::fromConfig();

        $this->assertSame('本文', $notion->getPageBody('page-one', $budget));
        try {
            $notion->getPageBody('page-two', $budget);
            $this->fail('A second page body must not receive a fresh synchronization budget.');
        } catch (ExternalApiException $exception) {
            $this->assertSame('notion_sync_limit_exceeded', $exception->errorCode);
            $this->assertFalse($exception->retryable);
        }
        Http::assertSentCount(1);
    }

    public function test_operation_table_accepts_retryable_failure_state(): void
    {
        $run = SyncRun::query()->create([
            'type' => 'notion_import',
            'status' => 'failed',
            'retryable' => true,
            'error_code' => 'notion_http_429',
        ]);

        $this->assertTrue($run->retryable);
    }

    public function test_import_job_can_be_added_to_a_real_batch(): void
    {
        $batch = Bus::batch([
            new ImportNotionPages('run-id', []),
        ]);

        $this->assertInstanceOf(PendingBatch::class, $batch);
    }

    public function test_restore_finishes_with_a_warning_and_imports_the_corrected_page_after_checkpoint(): void
    {
        $start = now()->startOfSecond();
        $this->travelTo($start);
        $editedAt = $start->toIso8601String();
        $limited = $this->notionPage('limited-page', $editedAt);
        $valid = $this->notionPage('valid-page', $editedAt);
        $valid['properties']['Date']['date']['start'] = '2026-08-02';
        $notion = \Mockery::mock(NotionClient::class)->makePartial();
        $this->app->instance(NotionClient::class, $notion);
        $notion->shouldReceive('queryDataSource')->once()->with(null, null)
            ->andReturn(['results' => [$limited, $valid]]);
        $notion->shouldReceive('getPageBody')->once()
            ->with('limited-page', \Mockery::type(NotionSyncTraversalBudget::class))
            ->andThrow(new ExternalApiException('notion_block_traversal_limit'));
        $notion->shouldReceive('getPageBody')->once()
            ->with('valid-page', \Mockery::type(NotionSyncTraversalBudget::class))->andReturn('有効な本文');

        $run = SyncRun::query()->create(['type' => 'notion_import']);
        (new ProcessNotionSync($run->id))->handle($notion);

        $run->refresh();
        $this->assertSame('succeeded', $run->status);
        $this->assertSame(2, $run->processed);
        $this->assertSame(1, $run->imported);
        $this->assertSame(1, $run->skipped_invalid);
        $this->assertCount(1, $run->warnings);
        $this->assertStringContainsString('limited-page', $run->warnings[0]);
        $this->assertStringContainsString('読み取り上限', $run->warnings[0]);
        $this->assertDatabaseHas('wallpapers', ['notion_page_id' => 'valid-page']);
        $this->assertDatabaseMissing('wallpapers', ['notion_page_id' => 'limited-page']);
        $this->assertSame($editedAt, AppSetting::read('notion_last_successful_sync_at'));

        $this->travel(10)->minutes();
        $limited['last_edited_time'] = now()->toIso8601String();
        $notion->shouldReceive('queryDataSource')->once()->with(null, $start->copy()->subMinute()->toIso8601String())
            ->andReturn(['results' => [$limited]]);
        $notion->shouldReceive('getPageBody')->once()
            ->with('limited-page', \Mockery::type(NotionSyncTraversalBudget::class))->andReturn('修正済みの本文');
        $next = SyncRun::query()->create(['type' => 'notion_import']);
        (new ProcessNotionSync($next->id))->handle($notion);

        $next->refresh();
        $this->assertSame('succeeded', $next->status);
        $this->assertSame(1, $next->imported);
        $this->assertSame(0, $next->skipped_invalid);
        $this->assertDatabaseHas('wallpapers', ['notion_page_id' => 'limited-page', 'overview' => '修正済みの本文']);
    }

    public function test_retried_skip_is_counted_once_and_preserves_other_warnings(): void
    {
        $run = SyncRun::query()->create(['type' => 'notion_import', 'warnings' => ['既存の警告']]);
        $notion = \Mockery::mock(NotionClient::class);
        $notion->shouldReceive('getPageBody')->once()
            ->with('limited-page', \Mockery::type(NotionSyncTraversalBudget::class))
            ->andThrow(new ExternalApiException('notion_block_traversal_limit'));
        $job = new ImportNotionPages($run->id, [['page_id' => 'limited-page', 'target_date' => '2026-08-03']]);
        $job->handle($notion);
        $job->handle($notion);

        $run->refresh();
        $this->assertSame(1, $run->processed);
        $this->assertSame(1, $run->skipped_invalid);
        $this->assertCount(2, $run->warnings);
        $this->assertContains('既存の警告', $run->warnings);
    }

    public static function integrationErrors(): array
    {
        return [
            'missing permissions' => ['notion_http_403', false],
            'temporary service failure' => ['notion_temporarily_unavailable', true],
        ];
    }

    #[DataProvider('integrationErrors')]
    public function test_import_job_propagates_integration_errors(string $code, bool $retryable): void
    {
        $run = SyncRun::query()->create(['type' => 'notion_import']);
        $exception = new ExternalApiException($code, $retryable);
        $notion = \Mockery::mock(NotionClient::class);
        $notion->shouldReceive('getPageBody')
            ->once()
            ->with('page-id', \Mockery::type(NotionSyncTraversalBudget::class))
            ->andThrow($exception);
        $job = (new ImportNotionPages($run->id, [[
            'page_id' => 'page-id',
            'target_date' => '2026-08-03',
            'price_vnd' => 0,
            'title' => '上限超過',
        ]]))->withFakeQueueInteractions();

        try {
            $job->handle($notion);
            $this->fail('Expected exception was not thrown.');
        } catch (ExternalApiException $caught) {
            $this->assertSame($exception, $caught);
        }

        if ($retryable) {
            $job->assertNotFailed();
        } else {
            $job->assertFailedWith($exception);
        }
        $run->refresh();
        $this->assertSame(0, $run->processed);
        $this->assertNull($run->warnings);
    }

    public function test_sync_uses_incremental_filter_and_keeps_latest_duplicate_without_fetching_body(): void
    {
        config(['lucky.notion.token' => 'test']);
        AppSetting::write('notion_last_successful_sync_at', '2026-07-29T10:00:00+07:00');
        Bus::fake();
        Http::fake(function (Request $request) {
            if ($request->method() === 'GET') {
                return Http::response([
                    'properties' => [
                        'Date' => ['id' => 'date-id'],
                        'Price' => ['id' => 'price-id'],
                        'title' => ['id' => 'title-id'],
                    ],
                ]);
            }

            $this->assertStringContainsString('filter_properties=date-id', $request->url());
            $this->assertSame(
                '2026-07-29T09:59:00+07:00',
                data_get($request->data(), 'filter.last_edited_time.on_or_after'),
            );

            return Http::response([
                'results' => [
                    $this->notionPage('old-page', '2026-07-28T00:00:00.000Z'),
                    $this->notionPage('latest-page', '2026-07-29T00:00:00.000Z'),
                ],
                'has_more' => false,
                'next_cursor' => null,
            ]);
        });

        $run = SyncRun::query()->create(['type' => 'notion_import']);
        app()->call([new ProcessNotionSync($run->id), 'handle']);

        $run->refresh();
        $this->assertCount(1, $run->warnings);
        $this->assertSame(1, $run->total);
        Bus::assertBatched(function (PendingBatch $batch): bool {
            $job = $batch->jobs->first();

            foreach ([...$batch->thenCallbacks(), ...$batch->catchCallbacks()] as $callback) {
                if ((new \ReflectionFunction($callback->getClosure()))->getClosureThis() !== null) {
                    return false;
                }
            }

            return $job instanceof ImportNotionPages
                && $job->candidates[0]['page_id'] === 'latest-page'
                && count($job->candidates) === 1;
        });
        Http::assertSentCount(2);
    }

    public function test_database_failure_does_not_count_as_an_existing_wallpaper(): void
    {
        $run = SyncRun::query()->create(['type' => 'notion_import']);
        $notion = \Mockery::mock(NotionClient::class);
        $notion->shouldReceive('getPageBody')->once()
            ->with('valid-page', \Mockery::type(NotionSyncTraversalBudget::class))->andReturn('有効な本文');
        $failure = new QueryException('sqlite', 'insert', [], new \RuntimeException('Test database failure'));
        Wallpaper::creating(static fn () => throw $failure);

        $job = new ImportNotionPages($run->id, [[
            'page_id' => 'valid-page', 'target_date' => '2026-08-03', 'price_vnd' => 0, 'title' => '正常',
        ]]);
        try {
            $job->handle($notion);
            $this->fail('Expected database error.');
        } catch (QueryException $caught) {
            $this->assertSame($failure, $caught);
        }
        $run->refresh();
        $this->assertSame(0, $run->skipped_existing);
        $this->assertSame(0, $run->processed);
    }

    public function test_import_skips_invalid_values_and_queues_one_bounded_job(): void
    {
        $valid = $this->notionPage('valid', '2026-08-01T00:00:00Z');
        $second = $this->notionPage('second', '2026-08-01T00:00:00Z');
        $second['properties']['Date']['date']['start'] = '2026-08-02';
        $invalid = [];
        foreach ([
            ['Price.number', -1], ['Price.number', 1.5], ['Price.number', 1e30],
            ['Date.date.start', '2026-02-30'], ['Date.date.start', '0999-01-01'],
            ['title.title.0.plain_text', str_repeat('字', 256)],
        ] as [$key, $value]) {
            $page = $this->notionPage('bad-page', '2026-08-01T12:00:00Z');
            data_set($page['properties'], $key, $value);
            $invalid[] = $page;
        }
        $notion = \Mockery::mock(NotionClient::class)->makePartial();
        $notion->shouldReceive('queryDataSource')->once()->andReturn(['results' => [$valid, ...$invalid, $second]]);
        Bus::fake();
        $run = SyncRun::query()->create(['type' => 'notion_import']);
        (new ProcessNotionSync($run->id))->handle($notion);

        $this->assertSame(count($invalid), $run->refresh()->skipped_invalid);
        Bus::assertBatched(function (PendingBatch $batch): bool {
            $job = $batch->jobs->sole();

            return $job instanceof ImportNotionPages
                && array_column($job->candidates, 'page_id') === ['valid', 'second'];
        });
    }

    public function test_restore_fails_closed_at_the_query_page_limit(): void
    {
        config(['lucky.notion.max_sync_query_pages' => 2]);
        $notion = \Mockery::mock(NotionClient::class)->makePartial();
        $notion->shouldReceive('queryDataSource')->once()->with(null, null)->andReturn([
            'results' => [], 'has_more' => true, 'next_cursor' => 'second-page',
        ]);
        $notion->shouldReceive('queryDataSource')->once()->with('second-page', null)->andReturn([
            'results' => [], 'has_more' => true, 'next_cursor' => 'third-page',
        ]);
        Bus::fake();
        $run = SyncRun::query()->create(['type' => 'notion_import']);

        (new ProcessNotionSync($run->id))->handle($notion);

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertSame('notion_sync_limit_exceeded', $run->error_code);
        $this->assertFalse($run->retryable);
        Bus::assertBatchCount(0);
    }

    public function test_restore_fails_closed_when_a_cursor_repeats(): void
    {
        $notion = \Mockery::mock(NotionClient::class)->makePartial();
        $notion->shouldReceive('queryDataSource')->once()->with(null, null)->andReturn([
            'results' => [], 'has_more' => true, 'next_cursor' => 'repeated',
        ]);
        $notion->shouldReceive('queryDataSource')->once()->with('repeated', null)->andReturn([
            'results' => [], 'has_more' => true, 'next_cursor' => 'repeated',
        ]);
        Bus::fake();
        $run = SyncRun::query()->create(['type' => 'notion_import']);

        (new ProcessNotionSync($run->id))->handle($notion);

        $this->assertSame('failed', $run->refresh()->status);
        $this->assertSame('notion_sync_limit_exceeded', $run->error_code);
        Bus::assertBatchCount(0);
    }

    public function test_restore_fails_closed_above_the_unique_candidate_limit(): void
    {
        config(['lucky.notion.max_sync_candidates' => 1]);
        $first = $this->notionPage('first', '2026-08-01T00:00:00Z');
        $second = $this->notionPage('second', '2026-08-01T00:00:00Z');
        $second['properties']['Date']['date']['start'] = '2026-08-02';
        $notion = \Mockery::mock(NotionClient::class)->makePartial();
        $notion->shouldReceive('queryDataSource')->once()->with(null, null)->andReturn([
            'results' => [$first, $second], 'has_more' => false, 'next_cursor' => null,
        ]);
        Bus::fake();
        $run = SyncRun::query()->create(['type' => 'notion_import']);

        (new ProcessNotionSync($run->id))->handle($notion);

        $this->assertSame('failed', $run->refresh()->status);
        $this->assertSame('notion_sync_limit_exceeded', $run->error_code);
        Bus::assertBatchCount(0);
    }

    private function notionPage(string $id, string $editedAt): array
    {
        return [
            'id' => $id,
            'last_edited_time' => $editedAt,
            'properties' => [
                'Date' => ['date' => ['start' => '2026-08-01']],
                'Price' => ['number' => 0],
                'title' => ['title' => [['plain_text' => '重複候補']]],
            ],
        ];
    }
}
