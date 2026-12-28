<?php

namespace Tests\Feature;

use App\Exceptions\ExternalApiException;
use App\Jobs\ImportNotionPages;
use App\Jobs\ProcessNotionSync;
use App\Jobs\SyncWallpaperResultToNotion;
use App\Models\SyncRun;
use App\Models\User;
use App\Models\Wallpaper;
use App\Services\ImageService;
use App\Services\KigakuPolicy;
use App\Services\NotionClient;
use App\Services\NotionSyncTraversalBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\KigakuFixtures;
use Tests\Support\NotionFixtures;
use Tests\TestCase;

class NotionBackupTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_page_shares_notion_configuration_without_exposing_token(): void
    {
        config(['lucky.notion.token' => 'secret-test-token']);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/settings/notion-backup')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('settings/notion-backup', false)
                ->where('integrations.notion.configured', true)
                ->where('latestRestore', null)
                ->missing('integrations.notion.token'));
    }

    public function test_restore_is_rejected_without_creating_a_run_when_notion_is_not_configured(): void
    {
        config(['lucky.notion.token' => null]);
        Queue::fake();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from('/settings/notion-backup')
            ->post('/notion-syncs')
            ->assertRedirect('/settings/notion-backup')
            ->assertSessionHasErrors([
                'restore' => 'NOTION_TOKENが未設定のため、バックアップから復元できません。',
            ]);

        $this->assertDatabaseCount('sync_runs', 0);
        Queue::assertNotPushed(ProcessNotionSync::class);
    }

    public function test_restore_queues_the_existing_import_job_when_notion_is_configured(): void
    {
        config(['lucky.notion.token' => 'test']);
        Queue::fake();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from('/settings/notion-backup')
            ->post('/notion-syncs')
            ->assertRedirect('/settings/notion-backup')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('operationId');

        $run = SyncRun::query()->sole();
        $this->assertSame('notion_import', $run->type);
        Queue::assertPushed(
            ProcessNotionSync::class,
            fn (ProcessNotionSync $job): bool => $job->runId === $run->id,
        );
    }

    public function test_successful_backup_deletes_local_image_when_configured(): void
    {
        config(['lucky.image.delete_after_notion_backup' => true]);

        [$wallpaper, $run, $notion, $images] = $this->prepareWallpaperBackup();

        (new SyncWallpaperResultToNotion($wallpaper->id, $run->id))->handle($notion, $images);

        Storage::disk('local')->assertMissing('wallpapers/backup.jpg');
        $this->assertDatabaseHas('wallpapers', [
            'id' => $wallpaper->id,
            'image_disk' => null,
            'image_path' => null,
            'image_bytes' => null,
            'notion_image_sha256' => hash('sha256', 'upload-bytes'),
            'state' => 'archived',
        ]);
    }

    public function test_successful_backup_keeps_local_image_when_deletion_is_disabled(): void
    {
        config(['lucky.image.delete_after_notion_backup' => false]);

        [$wallpaper, $run, $notion, $images] = $this->prepareWallpaperBackup();

        (new SyncWallpaperResultToNotion($wallpaper->id, $run->id))->handle($notion, $images);

        Storage::disk('local')->assertExists('wallpapers/backup.jpg');
        $this->assertDatabaseHas('wallpapers', [
            'id' => $wallpaper->id,
            'image_disk' => 'local',
            'image_path' => 'wallpapers/backup.jpg',
            'image_bytes' => 11,
            'notion_image_sha256' => hash('sha256', 'upload-bytes'),
            'state' => 'result_synced',
        ]);
    }

    public function test_new_backup_contains_kigaku_judgement_and_restore_keeps_it_as_unclassified_text(): void
    {
        $wallpaper = KigakuFixtures::wallpaper('2026-10-22', attributes: ['prize_vnd' => 1000]);
        $body = $wallpaper->compositionDetails();
        $this->assertStringContainsString('九星気学の判定', $body);
        $this->assertStringContainsString('主方位: 北', $body);
        $this->assertStringContainsString('採用方式:', $body);
        $this->assertStringContainsString('判断根拠:', $body);
        $this->assertStringNotContainsString('参照資料:', $body);

        $run = SyncRun::query()->create(['type' => 'notion_result', 'wallpaper_id' => $wallpaper->id]);
        $notion = Mockery::mock(NotionClient::class);
        $notion->shouldReceive('findPagesByDate')->once()->with('2026-10-22')->andReturn([]);
        $notion->shouldReceive('createWallpaperPage')->once()->with(Mockery::on(
            fn (array $data): bool => $data['body'] === $body && $data['target_date'] === '2026-10-22',
        ))->andReturn('new-page');
        $notion->shouldReceive('getWallpaperPage')->twice()->with('new-page', '2026-10-22')->andReturn(['id' => 'new-page']);
        $notion->shouldReceive('updateResult')->once()->with('new-page', '2026-10-22', 1000, null, null);
        $notion->shouldReceive('parseCandidate')->once()->andReturn(['target_date' => '2026-10-22', 'price_vnd' => 1000]);
        (new SyncWallpaperResultToNotion($wallpaper->id, $run->id))->handle($notion, app(ImageService::class));
        $this->assertSame('new-page', $wallpaper->refresh()->notion_page_id);

        $restoredDate = '2026-10-23';
        $restore = SyncRun::query()->create(['type' => 'notion_import']);
        $reader = Mockery::mock(NotionClient::class);
        $reader->shouldReceive('getPageBody')->once()
            ->with('restore-page', Mockery::type(NotionSyncTraversalBudget::class))->andReturn($body);
        (new ImportNotionPages($restore->id, [[
            'target_date' => $restoredDate, 'page_id' => 'restore-page', 'title' => '復元した壁紙', 'price_vnd' => 1000,
        ]]))->handle($reader);
        $restored = Wallpaper::query()->where('target_date', $restoredDate)->sole();
        $this->assertStringContainsString('主方位: 北', $restored->composition);
        $this->assertNull($restored->kigaku());
        $this->assertSame('legacy', KigakuPolicy::group($restored->kigaku()));
        $this->assertTrue($restored->canReadNotionImage());
    }

    public function test_price_only_update_keeps_an_imported_image_readable(): void
    {
        config(['lucky.notion.token' => 'test']);
        $wallpaper = Wallpaper::factory()->create([
            'notion_page_id' => 'page-id', 'state' => 'imported', 'source' => 'notion',
            'uses_imported_notion_image' => true, 'prize_vnd' => 1000,
        ]);
        $run = SyncRun::query()->create(['type' => 'notion_result', 'wallpaper_id' => $wallpaper->id]);
        $page = NotionFixtures::page('page-id', $wallpaper->target_date->toDateString(), price: 1000);
        Http::preventStrayRequests();
        Http::fake(['api.notion.com/v1/pages/page-id' => Http::response($page)]);
        (new SyncWallpaperResultToNotion($wallpaper->id, $run->id))->handle(app(NotionClient::class), app(ImageService::class));
        $this->assertSame('result_synced', $wallpaper->refresh()->state);
        $this->assertTrue($wallpaper->canReadNotionImage());
        $this->assertNull($wallpaper->expectedNotionImageHash());
    }

    /**
     * @return array{Wallpaper, SyncRun, NotionClient, ImageService}
     */
    private function prepareWallpaperBackup(?array $metadata = null, string $downloaded = 'upload-bytes', ?array $nextPage = null): array
    {
        Storage::fake('local');
        Storage::disk('local')->put('wallpapers/backup.jpg', 'image-bytes');

        $wallpaper = Wallpaper::factory()->create([
            'target_date' => '2026-07-30',
            'notion_page_id' => 'page-id',
            'prize_vnd' => 1000,
            'image_disk' => 'local',
            'image_path' => 'wallpapers/backup.jpg',
            'image_bytes' => 11,
            'image_sha256' => hash('sha256', 'image-bytes'),
        ]);
        $run = SyncRun::query()->create([
            'wallpaper_id' => $wallpaper->id,
            'type' => 'notion_result',
        ]);

        config(['lucky.notion.token' => 'test']);
        Http::preventStrayRequests();
        $url = 'https://files.example.test/backup.jpg';
        $page = $metadata ?? NotionFixtures::page('page-id', '2026-07-30', $url, 1000);
        Http::fake([
            'api.notion.com/v1/pages/page-id' => Http::sequence()->push($page)->whenEmpty(Http::response($nextPage ?? $page)),
            'api.notion.com/v1/file_uploads' => Http::response(['id' => 'upload-id']),
            'api.notion.com/v1/file_uploads/upload-id/send' => Http::response([]),
            $url => Http::response($downloaded),
        ]);
        $images = Mockery::mock(ImageService::class)->makePartial();
        $images->shouldReceive('fitForNotion')->with('image-bytes')->andReturn('upload-bytes');

        return [$wallpaper, $run, app(NotionClient::class), $images];
    }

    public function test_missing_local_image_without_a_verified_backup_stops_before_updating_notion(): void
    {
        [$wallpaper, $run, $notion, $images] = $this->prepareWallpaperBackup();
        Storage::disk('local')->delete('wallpapers/backup.jpg');

        try {
            (new SyncWallpaperResultToNotion($wallpaper->id, $run->id))->handle($notion, $images);
            $this->fail('A missing image requires a previously verified backup.');
        } catch (ExternalApiException $exception) {
            $this->assertSame('local_backup_image_missing', $exception->errorCode);
            $this->assertFalse($exception->retryable);
        }
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
        $this->assertNull($wallpaper->refresh()->result_synced_at);
    }

    public function test_missing_notion_file_url_keeps_the_local_image_for_retry(): void
    {
        $page = NotionFixtures::page('page-id', '2026-07-30', price: 1000);
        [$wallpaper, $run, $notion, $images] = $this->prepareWallpaperBackup(nextPage: $page);

        try {
            (new SyncWallpaperResultToNotion($wallpaper->id, $run->id))->handle($notion, $images);
            $this->fail('An unverified upload must not trigger local cleanup.');
        } catch (ExternalApiException $exception) {
            $this->assertSame('notion_file_verification_failed', $exception->errorCode);
            $this->assertTrue($exception->retryable);
        }
        Storage::disk('local')->assertExists('wallpapers/backup.jpg');
        $this->assertNull($wallpaper->refresh()->notion_image_sha256);
        $this->assertNull($wallpaper->result_synced_at);
    }

    public function test_remote_digest_mismatch_keeps_the_local_image_and_prior_archive_hash(): void
    {
        [$wallpaper, $run, $notion, $images] = $this->prepareWallpaperBackup(downloaded: 'different-bytes');
        $oldHash = hash('sha256', 'previous-backup');
        $wallpaper->update(['notion_image_sha256' => $oldHash]);
        try {
            (new SyncWallpaperResultToNotion($wallpaper->id, $run->id))->handle($notion, $images);
            $this->fail('Digest mismatch must prevent local cleanup.');
        } catch (ExternalApiException $exception) {
            $this->assertSame('notion_image_integrity_mismatch', $exception->errorCode);
        }
        $this->assertSame('wallpapers/backup.jpg', $wallpaper->refresh()->image_path);
        $this->assertSame($oldHash, $wallpaper->notion_image_sha256);
        Storage::disk('local')->assertExists($wallpaper->image_path);
    }

    public function test_a_changed_local_image_is_kept_and_never_uploaded(): void
    {
        [$wallpaper, $run, $notion, $images] = $this->prepareWallpaperBackup();
        Storage::disk('local')->put('wallpapers/backup.jpg', 'changed locally');
        try {
            (new SyncWallpaperResultToNotion($wallpaper->id, $run->id))->handle($notion, $images);
            $this->fail('Unexpected local file accepted.');
        } catch (ExternalApiException $exception) {
            $this->assertSame('local_backup_image_integrity_failed', $exception->errorCode);
        }
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
        $this->assertSame('changed locally', Storage::disk('local')->get('wallpapers/backup.jpg'));
        $this->assertNull($wallpaper->refresh()->notion_image_sha256);
    }

    public function test_local_image_without_historic_digest_is_verified_against_uploaded_bytes(): void
    {
        [$wallpaper, $run, $notion, $images] = $this->prepareWallpaperBackup();
        $wallpaper->update(['image_sha256' => null]);
        (new SyncWallpaperResultToNotion($wallpaper->id, $run->id))->handle($notion, $images);
        $this->assertSame(hash('sha256', 'upload-bytes'), $wallpaper->refresh()->notion_image_sha256);
    }

    public function test_page_moved_during_upload_is_not_patched(): void
    {
        $changed = NotionFixtures::page('page-id', '2026-07-30', price: 1000);
        $changed['parent']['data_source_id'] = 'different-source';
        [$wallpaper, $run, $notion, $images] = $this->prepareWallpaperBackup(nextPage: $changed);
        try {
            (new SyncWallpaperResultToNotion($wallpaper->id, $run->id))->handle($notion, $images);
            $this->fail('Page must remain in the intended source before patch.');
        } catch (ExternalApiException $exception) {
            $this->assertSame('notion_wallpaper_page_mismatch', $exception->errorCode);
        }
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PATCH');
        Storage::disk('local')->assertExists('wallpapers/backup.jpg');
    }

    public function test_backup_retry_finishes_after_a_verified_file_was_already_unlinked(): void
    {
        [$wallpaper, $run, $notion, $images] = $this->prepareWallpaperBackup();
        $wallpaper->update(['notion_image_sha256' => hash('sha256', 'upload-bytes')]);
        Storage::disk('local')->delete('wallpapers/backup.jpg');
        (new SyncWallpaperResultToNotion($wallpaper->id, $run->id))->handle($notion, $images);
        $this->assertSame('archived', $wallpaper->refresh()->state);
        $this->assertNull($wallpaper->image_path);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    #[DataProvider('invalidPageMetadata')]
    public function test_invalid_backup_destination_is_rejected_before_any_transfer(string $key, mixed $value): void
    {
        $page = NotionFixtures::page('page-id', '2026-07-30');
        data_set($page, $key, $value);
        [$wallpaper, $run, $notion, $images] = $this->prepareWallpaperBackup($page);
        try {
            (new SyncWallpaperResultToNotion($wallpaper->id, $run->id))->handle($notion, $images);
            $this->fail('Unexpected backup destination accepted.');
        } catch (ExternalApiException $exception) {
            $this->assertSame('notion_wallpaper_page_mismatch', $exception->errorCode);
        }
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
        Storage::disk('local')->assertExists('wallpapers/backup.jpg');
    }

    public static function invalidPageMetadata(): array
    {
        return [
            ['parent.data_source_id', 'another-source'],
            ['parent.type', 'page_id'],
            ['properties.Date.date.start', '2026-07-31'],
            ['in_trash', true],
            ['archived', true],
            ['object', 'block'],
            ['id', 'another-page'],
        ];
    }
}
