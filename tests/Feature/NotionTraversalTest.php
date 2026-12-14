<?php

namespace Tests\Feature;

use App\Exceptions\ExternalApiException;
use App\Exceptions\NotionSyncYield;
use App\Models\SyncRun;
use App\Services\NotionClient;
use App\Services\NotionSyncTraversalBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotionTraversalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lucky.notion.token' => 'test']);
        Http::preventStrayRequests();
    }

    public function test_nested_body_resumes_in_order_across_job_boundaries_without_refetching(): void
    {
        config(['lucky.notion.max_job_block_pages' => 1]);
        Http::fake([
            'api.notion.com/v1/blocks/root/children*' => Http::sequence()
                ->push([
                    'results' => [
                        $this->block('親') + ['id' => 'child', 'has_children' => true, 'metadata' => 'omit-me'],
                        $this->block('弟'),
                    ],
                    'has_more' => true, 'next_cursor' => 'next',
                ])
                ->push(['results' => [$this->block('末尾')]]),
            'api.notion.com/v1/blocks/child/children*' => Http::response(['results' => [$this->block('子')]]),
        ]);
        $run = SyncRun::query()->create(['type' => 'notion_import']);
        $client = app(NotionClient::class);

        foreach ([1, 2] as $pages) {
            try {
                $client->getPageBody('root', NotionSyncTraversalBudget::fromConfig($run->id));
                $this->fail('Expected a continuation before the next request.');
            } catch (NotionSyncYield) {
                $this->assertSame($pages, $run->refresh()->notion_pages);
                $this->assertStringNotContainsString('omit-me', json_encode($run->notion_traversal, JSON_THROW_ON_ERROR));
                $this->assertArrayNotHasKey('notion_traversal', $run->toArray());
            }
        }

        $body = $client->getPageBody('root', NotionSyncTraversalBudget::fromConfig($run->id));
        $this->assertSame("親\n子\n弟\n末尾", $body);
        $this->assertSame(3, $run->refresh()->notion_pages);
        $this->assertSame(4, $run->notion_blocks);
        $this->assertSame(strlen($body), $run->notion_bytes);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'start_cursor=next'));
    }

    public function test_transient_read_spends_one_request_and_resumes_from_the_failed_cursor(): void
    {
        config(['lucky.notion.max_sync_block_pages' => 3]);
        $run = SyncRun::query()->create(['type' => 'notion_import']);
        $client = app(NotionClient::class);
        $attempts = 0;
        Http::fake(function (Request $request, array $options) use (&$attempts, $run) {
            $this->assertSame(++$attempts, $run->refresh()->notion_pages);
            $this->assertSame(12, $options['timeout']);
            $this->assertFalse($options['allow_redirects']);
            if ($attempts === 1) {
                return Http::response(['results' => [$this->block('a')], 'has_more' => true, 'next_cursor' => 'second']);
            }
            $this->assertStringContainsString('start_cursor=second', $request->url());

            return $attempts === 2 ? Http::response([], 503) : Http::response(['results' => [$this->block('b')]]);
        });
        try {
            $client->getPageBody('root', NotionSyncTraversalBudget::fromConfig($run->id));
            $this->fail('The worker must handle transient errors.');
        } catch (ExternalApiException $exception) {
            $this->assertTrue($exception->retryable);
            $this->assertSame(2, $run->refresh()->notion_pages);
        }

        $this->assertSame("a\nb", $client->getPageBody('root', NotionSyncTraversalBudget::fromConfig($run->id)));
        try {
            $client->getPageBody('another', NotionSyncTraversalBudget::fromConfig($run->id));
            $this->fail('The failed attempt must still count against the run.');
        } catch (ExternalApiException $exception) {
            $this->assertSame('notion_sync_limit_exceeded', $exception->errorCode);
            $this->assertFalse($exception->retryable);
        }
        Http::assertSentCount(3);
    }

    public function test_repeated_block_cursor_stops_before_a_third_request_even_after_resuming(): void
    {
        config(['lucky.notion.max_job_block_pages' => 1]);
        $run = SyncRun::query()->create(['type' => 'notion_import']);
        Http::fake(['api.notion.com/v1/blocks/root/children*' => Http::response([
            'results' => [], 'has_more' => true, 'next_cursor' => 'same',
        ])]);
        $client = app(NotionClient::class);
        try {
            $client->getPageBody('root', NotionSyncTraversalBudget::fromConfig($run->id));
            $this->fail('The first slice should yield.');
        } catch (NotionSyncYield) {
            Http::assertSentCount(1);
        }

        try {
            $client->getPageBody('root', NotionSyncTraversalBudget::fromConfig($run->id));
            $this->fail('Repeated block cursors must not return truncated text.');
        } catch (ExternalApiException $exception) {
            $this->assertSame('notion_block_traversal_limit', $exception->errorCode);
        }
        Http::assertSentCount(2);
    }

    public static function contentLimits(): array
    {
        return [
            'blocks' => ['max_sync_blocks', 1],
            'bytes' => ['max_sync_body_bytes', 4],
        ];
    }

    #[DataProvider('contentLimits')]
    public function test_oversized_body_warning_still_charges_the_run(string $setting, int $limit): void
    {
        config(['lucky.notion.max_page_body_bytes' => 3, 'lucky.notion.'.$setting => $limit]);
        $run = SyncRun::query()->create(['type' => 'notion_import']);
        Http::fakeSequence()
            ->push(['results' => [$this->block('1234')]])
            ->push(['results' => [$this->block('5')]]);
        $client = app(NotionClient::class);

        foreach (['large' => 'notion_block_traversal_limit', 'small' => 'notion_sync_limit_exceeded'] as $id => $error) {
            try {
                $client->getPageBody($id, NotionSyncTraversalBudget::fromConfig($run->id));
                $this->fail('Limit must survive job boundaries.');
            } catch (ExternalApiException $exception) {
                $this->assertSame($error, $exception->errorCode);
            }
        }
        Http::assertSentCount(2);
    }

    public function test_range_uses_inclusive_date_filters_with_the_same_pagination_cursor(): void
    {
        Http::fakeSequence()
            ->push(['properties' => []])
            ->push(['results' => []]);

        app(NotionClient::class)->queryRestoreRange('next', '2026-08-01', '2026-08-31');

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['start_cursor'] === 'next'
            && $request['filter'] === ['and' => [
                ['property' => 'Date', 'date' => ['on_or_after' => '2026-08-01']],
                ['property' => 'Date', 'date' => ['on_or_before' => '2026-08-31']],
            ]]);
    }

    private function block(string $text): array
    {
        return ['type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => $text]]]];
    }
}
