<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Wallpaper;
use App\Services\ImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NotionFixtures;
use Tests\TestCase;

class WallpaperImageRestoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_image_is_restored_from_notion_to_local_storage(): void
    {
        config([
            'lucky.notion.token' => 'test',
            'lucky.image.disk' => 'local',
            'lucky.image.width' => 20,
            'lucky.image.height' => 30,
        ]);
        Storage::fake('local');
        $user = User::factory()->create();
        $wallpaper = Wallpaper::factory()->state(['source' => 'notion', 'uses_imported_notion_image' => true])->create([
            'state' => 'archived',
            'notion_page_id' => 'notion-page-id',
            'image_disk' => null,
            'image_path' => null,
        ]);
        $fileUrl = 'https://files.example.com/notion-wallpaper.png';
        Http::fake([
            'api.notion.com/v1/pages/notion-page-id' => Http::response(NotionFixtures::page('notion-page-id', $wallpaper->target_date->toDateString(), $fileUrl)),
            $fileUrl => Http::response($this->pngBytes(), 200, ['Content-Type' => 'image/png']),
        ]);

        $this->actingAs($user)
            ->from("/wallpapers/{$wallpaper->id}")
            ->post("/wallpapers/{$wallpaper->id}/restore-image")
            ->assertRedirect("/wallpapers/{$wallpaper->id}")
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Notionから画像ファイルを復元しました。');

        $wallpaper->refresh();
        $this->assertSame('archived', $wallpaper->state);
        $this->assertSame('local', $wallpaper->image_disk);
        $this->assertNotNull($wallpaper->image_path);
        $this->assertSame('image/jpeg', $wallpaper->image_mime);
        $this->assertSame(hash('sha256', $this->pngBytes()), $wallpaper->notion_image_sha256);
        Storage::disk('local')->assertExists($wallpaper->image_path);
        $size = getimagesizefromstring(Storage::disk('local')->get($wallpaper->image_path));
        $this->assertIsArray($size);
        $this->assertSame([20, 30], array_slice($size, 0, 2));
        Http::assertSentCount(2);
    }

    public function test_restore_returns_error_when_notion_page_has_no_image_file(): void
    {
        config(['lucky.notion.token' => 'test']);
        Storage::fake('local');
        $user = User::factory()->create();
        $wallpaper = Wallpaper::factory()->state(['source' => 'notion', 'uses_imported_notion_image' => true])->create([
            'notion_page_id' => 'notion-page-id',
            'image_disk' => null,
            'image_path' => null,
        ]);
        Http::fake([
            'api.notion.com/v1/pages/notion-page-id' => Http::response(NotionFixtures::page('notion-page-id', $wallpaper->target_date->toDateString())),
        ]);

        $this->actingAs($user)
            ->from("/wallpapers/{$wallpaper->id}")
            ->post("/wallpapers/{$wallpaper->id}/restore-image")
            ->assertRedirect("/wallpapers/{$wallpaper->id}")
            ->assertSessionHasErrors([
                'restoreImage' => 'Notionバックアップに画像ファイルがありません。',
            ]);

        $this->assertNull($wallpaper->refresh()->image_path);
        Http::assertSentCount(1);
    }

    public function test_restore_returns_error_when_notion_image_url_is_missing(): void
    {
        config(['lucky.notion.token' => 'test']);
        Storage::fake('local');
        $user = User::factory()->create();
        $wallpaper = Wallpaper::factory()->state(['source' => 'notion', 'uses_imported_notion_image' => true])->create([
            'notion_page_id' => 'notion-page-id',
            'image_disk' => null,
            'image_path' => null,
        ]);
        $fileUrl = 'https://files.example.com/missing-wallpaper.jpg';
        Http::fake([
            'api.notion.com/v1/pages/notion-page-id' => Http::response(NotionFixtures::page('notion-page-id', $wallpaper->target_date->toDateString(), $fileUrl)),
            $fileUrl => Http::response([], 404),
        ]);

        $this->actingAs($user)
            ->from("/wallpapers/{$wallpaper->id}")
            ->post("/wallpapers/{$wallpaper->id}/restore-image")
            ->assertRedirect("/wallpapers/{$wallpaper->id}")
            ->assertSessionHasErrors([
                'restoreImage' => 'Notionバックアップに画像ファイルがありません。',
            ]);

        $this->assertNull($wallpaper->refresh()->image_path);
        Http::assertSentCount(2);
    }

    public function test_oversized_notion_image_is_rejected_before_restore(): void
    {
        config([
            'lucky.notion.token' => 'test',
            'lucky.image.disk' => 'local',
        ]);
        Storage::fake('local');
        $user = User::factory()->create();
        $wallpaper = Wallpaper::factory()->state(['source' => 'notion', 'uses_imported_notion_image' => true])->create([
            'notion_page_id' => 'notion-page-id',
            'image_disk' => null,
            'image_path' => null,
        ]);
        $fileUrl = 'https://files.example.com/oversized-wallpaper.png';
        $png = $this->pngBytes();
        config(['lucky.notion.max_download_bytes' => strlen($png) - 1]);
        Http::fake([
            'api.notion.com/v1/pages/notion-page-id' => Http::response(NotionFixtures::page('notion-page-id', $wallpaper->target_date->toDateString(), $fileUrl)),
            $fileUrl => Http::response($png, 200, ['Content-Type' => 'image/png']),
        ]);

        $this->actingAs($user)
            ->from("/wallpapers/{$wallpaper->id}")
            ->post("/wallpapers/{$wallpaper->id}/restore-image")
            ->assertRedirect("/wallpapers/{$wallpaper->id}")
            ->assertSessionHasErrors([
                'restoreImage' => 'Notionから画像ファイルを復元できませんでした。Notionバックアップと接続設定を確認して再試行してください。',
            ]);

        $this->assertNull($wallpaper->refresh()->image_path);
        Storage::disk('local')->assertDirectoryEmpty('wallpapers');
    }

    public function test_restore_returns_error_when_notion_backup_is_not_linked(): void
    {
        config(['lucky.notion.token' => 'test']);
        Storage::fake('local');
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $wallpaper = Wallpaper::factory()->state(['source' => 'notion', 'uses_imported_notion_image' => true])->create([
            'notion_page_id' => null,
            'image_disk' => null,
            'image_path' => null,
        ]);

        $this->actingAs($user)
            ->from("/wallpapers/{$wallpaper->id}")
            ->post("/wallpapers/{$wallpaper->id}/restore-image")
            ->assertRedirect("/wallpapers/{$wallpaper->id}")
            ->assertSessionHasErrors([
                'restoreImage' => 'Notionバックアップに画像ファイルがありません。',
            ]);

        Http::assertNothingSent();
    }

    public function test_generated_backup_rejects_changed_bytes_for_preview_download_and_restore(): void
    {
        config(['lucky.notion.token' => 'test']);
        Storage::fake('local');
        $expected = hash('sha256', 'previously verified backup');
        $wallpaper = Wallpaper::factory()->create([
            'notion_page_id' => 'notion-page-id', 'notion_image_sha256' => $expected, 'state' => 'archived',
        ]);
        $url = 'https://files.example.test/backup.png';
        Http::preventStrayRequests();
        Http::fake([
            'api.notion.com/v1/pages/notion-page-id' => Http::response(NotionFixtures::page('notion-page-id', $wallpaper->target_date->toDateString(), $url)),
            $url => fn () => Http::response($this->pngBytes()),
        ]);

        $this->actingAs(User::factory()->create());
        $this->get("/wallpapers/{$wallpaper->id}/preview")->assertConflict();
        $this->get("/wallpapers/{$wallpaper->id}/download")->assertConflict();
        $this->post("/wallpapers/{$wallpaper->id}/restore-image")
            ->assertSessionHasErrors(['restoreImage' => ImageService::BACKUP_INTEGRITY_MESSAGE]);
        $this->assertSame($expected, $wallpaper->refresh()->notion_image_sha256);
        $this->assertNull($wallpaper->image_path);
        Storage::disk('local')->assertDirectoryEmpty('wallpapers');
    }

    public function test_old_generated_backup_uses_the_retained_local_hash_only_when_bytes_match(): void
    {
        config(['lucky.notion.token' => 'test']);
        Storage::fake('local');
        $bytes = $this->pngBytes();
        $wallpaper = Wallpaper::factory()->create([
            'notion_page_id' => 'notion-page-id', 'image_sha256' => hash('sha256', $bytes), 'state' => 'archived',
        ]);
        $url = 'https://files.example.test/archive.png';
        Http::preventStrayRequests();
        Http::fake([
            'api.notion.com/v1/pages/notion-page-id' => Http::response(NotionFixtures::page('notion-page-id', $wallpaper->target_date->toDateString(), $url)),
            $url => fn () => Http::response($bytes),
        ]);
        $this->actingAs(User::factory()->create());
        $this->get("/wallpapers/{$wallpaper->id}/preview")->assertOk();
        $this->post("/wallpapers/{$wallpaper->id}/restore-image")->assertSessionHasNoErrors();
        $this->assertSame(hash('sha256', $bytes), $wallpaper->refresh()->notion_image_sha256);
        $this->assertNotNull($wallpaper->image_path);
    }

    public function test_generated_backup_without_a_hash_shows_recovery_guidance(): void
    {
        config(['lucky.notion.token' => 'test']);
        $wallpaper = Wallpaper::factory()->create(['notion_page_id' => 'notion-page-id', 'state' => 'archived']);
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());
        $this->get("/wallpapers/{$wallpaper->id}")->assertInertia(fn ($page) => $page
            ->where('downloadAvailable', false)->where('downloadUnavailableReason', ImageService::BACKUP_INTEGRITY_MESSAGE));
        $this->get("/wallpapers/{$wallpaper->id}/download")->assertConflict();
        $this->post("/wallpapers/{$wallpaper->id}/restore-image")
            ->assertSessionHasErrors(['restoreImage' => ImageService::BACKUP_INTEGRITY_MESSAGE]);
        Http::assertNothingSent();
    }

    public function test_notion_origin_alone_does_not_allow_unverified_reads_after_local_generation(): void
    {
        $wallpaper = Wallpaper::factory()->create([
            'source' => 'notion', 'state' => 'generated', 'notion_page_id' => 'page',
            'image_disk' => 'local', 'image_path' => 'wallpapers/local-image.jpg',
            'image_sha256' => hash('sha256', 'local-image'),
        ]);
        Storage::fake('local')->put($wallpaper->image_path, 'local-image');
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create())->delete("/wallpapers/{$wallpaper->id}/image")->assertSessionHasNoErrors();
        $this->assertSame(hash('sha256', 'local-image'), $wallpaper->refresh()->expectedNotionImageHash());
        $wallpaper->update(['notion_image_sha256' => null]);
        $this->assertFalse($wallpaper->canReadNotionImage());
        Http::assertNothingSent();
    }

    private function pngBytes(): string
    {
        $image = imagecreatetruecolor(10, 15);
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        $this->assertIsString($bytes);

        return $bytes;
    }
}
