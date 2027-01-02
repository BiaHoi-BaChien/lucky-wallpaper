<?php

namespace Tests\Feature;

use App\Jobs\GenerateWallpaper;
use App\Models\ApiRun;
use App\Models\User;
use App\Models\Wallpaper;
use App\Services\ImageService;
use App\Services\KigakuCalendar;
use App\Services\OpenAiClient;
use App\Services\WallpaperPromptService;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\KigakuFixtures as Fixtures;
use Tests\TestCase;

class ApiWallpaperWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        Queue::fake();
        config(['lucky.openai.api_key' => 'server-only-test-key', 'lucky.notion.token' => null]);
        $this->actingAs(User::factory()->create());
    }

    public function test_start_is_authenticated_validated_and_requires_a_key(): void
    {
        $this->app['auth']->forgetGuards();
        $this->post('/wallpapers/generate', ['target_date' => '2026-10-22'])->assertRedirect('/login');
        $this->actingAs(User::query()->sole());
        $this->post('/wallpapers/generate', ['target_date' => 'invalid'])->assertSessionHasErrors('target_date');
        config(['lucky.openai.api_key' => '   ']);
        $this->post('/wallpapers/generate', ['target_date' => '2026-10-22'])->assertSessionHasErrors('api_generation');
        $this->get('/wallpapers/create?date=2026-10-22')->assertInertia(fn (Assert $page) => $page->where('apiConfigured', false));
        $this->assertDatabaseCount('api_runs', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_start_queues_once_and_page_recovers_status_without_exposing_the_key(): void
    {
        $run = $this->start();
        $this->post('/wallpapers/generate', ['target_date' => '2026-10-22'])->assertRedirect('/wallpapers/create?date=2026-10-22');
        Queue::assertPushed(GenerateWallpaper::class, 1);
        $this->assertDatabaseCount('api_runs', 1);
        $this->assertDatabaseCount('wallpapers', 0);
        $this->get('/wallpapers/create?date=2026-10-22')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('apiConfigured', true)->where('apiGeneration.id', $run->id)->where('apiGeneration.status', 'queued')
            ->where('apiGeneration.generation_preview.direction', '東')->where('apiGeneration.generation_preview.design', null));
        $this->getJson('/operations/'.$run->id)->assertOk()->assertJsonPath('status', 'queued')
            ->assertJsonPath('generation_preview', [
                'direction' => '東', 'board' => '日盤', 'star' => '八白土星',
                'subject_position' => ['x_percent' => 70, 'y_percent' => 55],
                'fallback_reason' => null, 'motif_candidates' => ['山の稜線', '岩に根づく植物'], 'design' => null,
            ])
            ->assertJsonMissing(['api_key' => 'server-only-test-key']);
        $this->get('/wallpapers/create?date=2026-10-23')->assertInertia(fn (Assert $page) => $page->where('apiGeneration', null));
        $this->app['auth']->forgetGuards();
        $this->getJson('/operations/'.$run->id)->assertUnauthorized()->assertJsonMissingPath('generation_preview');
        Http::assertNothingSent();
    }

    public function test_dispatch_failure_clears_the_queued_preview(): void
    {
        $this->mock(Dispatcher::class)->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('queue unavailable'));
        $this->post('/wallpapers/generate', ['target_date' => '2026-10-22'])->assertSessionHasErrors('api_generation');

        $run = ApiRun::query()->sole();
        $this->assertSame('failed', $run->status);
        $this->assertSame('generation_dispatch_failed', $run->error_code);
        $this->assertNull($run->generation_preview);
        Http::assertNothingSent();
    }

    #[DataProvider('fallbackDirections')]
    public function test_preview_distinguishes_no_direction_from_calendar_failure(string $direction): void
    {
        $calendar = Mockery::mock(KigakuCalendar::class);
        if ($direction === '吉方位なし') {
            $calendar->shouldReceive('board')->andReturn(['center_star' => 2, 'branch' => 10]);
        } else {
            $calendar->shouldReceive('board')->andThrow(new \RuntimeException('unavailable'));
        }
        $this->app->instance(KigakuCalendar::class, $calendar);
        $run = $this->start();

        $this->getJson('/operations/'.$run->id)->assertOk()
            ->assertJsonPath('generation_preview.direction', $direction)
            ->assertJsonPath('generation_preview.board', null)->assertJsonPath('generation_preview.star', null)
            ->assertJsonPath('generation_preview.subject_position', ['x_percent' => 50, 'y_percent' => 55])
            ->assertJsonPath('generation_preview.motif_candidates', ['白い鳥', '銀白の自然石'])
            ->assertJsonPath('generation_preview.fallback_reason', fn (string $reason) => str_contains($reason, '六白金星'));
    }

    public static function fallbackDirections(): array
    {
        return [['吉方位なし'], ['判定不能']];
    }

    public function test_verified_design_is_visible_during_image_generation_and_cleared_on_failure(): void
    {
        $run = $this->start();
        $payload = Fixtures::currentPayload();
        $payload['overview'] = str_repeat('山の稜線', 200);
        $payload['art_style'] = '木版画のぼかし摺り';
        $payload['symbolism'] = 'private-symbolism';
        $progress = [];
        Http::fake(function (Request $request) use ($run, $payload, &$progress) {
            if (str_ends_with($request->url(), '/responses')) {
                $progress['planning'] = $this->getJson('/operations/'.$run->id);

                return Http::response($this->compositionResponse($payload));
            }
            $progress['drawing'] = $this->getJson('/operations/'.$run->id);
            $progress['reopened'] = $this->get('/wallpapers/create?date=2026-10-22');

            return Http::response(['error' => ['message' => 'private-error']], 500);
        });
        $this->handle($run);

        $progress['planning']->assertOk()->assertJsonPath('status', 'running')
            ->assertJsonPath('generation_preview.direction', '東')->assertJsonPath('generation_preview.design', null);
        $progress['drawing']->assertOk()->assertJsonPath('status', 'running')->assertJsonPath('wallpaper_id', null)
            ->assertJsonPath('generation_preview.direction', '東')
            ->assertJsonPath('generation_preview.design.motifs', ['山の稜線'])
            ->assertJsonPath('generation_preview.design.title', $payload['title'])
            ->assertJsonPath('generation_preview.design.art_style', $payload['art_style'])
            ->assertJsonPath('generation_preview.design.composition', $payload['composition'])
            ->assertJsonPath('generation_preview.design.color_wu_xing', $payload['color_wu_xing'])
            ->assertJsonPath('generation_preview.design.overview', fn (string $text) => mb_strlen($text) < 800 && str_ends_with($text, '…'))
            ->assertJsonMissingPath('input_hash')->assertJsonMissingPath('prompt')
            ->assertDontSee('private-symbolism')->assertDontSee('server-only-test-key');
        $progress['reopened']->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('apiGeneration.generation_preview', $progress['drawing']->json('generation_preview')));
        $this->getJson('/operations/'.$run->id)->assertOk()->assertJsonPath('status', 'failed')
            ->assertJsonPath('generation_preview', null)->assertDontSee('private-error');
        $this->assertNull($run->refresh()->generation_preview);
        Http::assertSentCount(2);
        $this->assertNothingWasSaved();
    }

    #[DataProvider('activeStatuses')]
    public function test_art_style_history_updates_preserve_active_generation_and_prevent_duplicate_runs(string $status): void
    {
        $run = $this->start();
        $run->update(['status' => $status]);
        Wallpaper::factory()->create(['target_date' => '2026-10-21', 'art_style' => '木版画']);

        $this->get('/wallpapers/create?date=2026-10-22')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('apiGeneration.id', $run->id)->where('apiGeneration.status', $status));
        $this->post('/wallpapers/generate', ['target_date' => '2026-10-22'])
            ->assertSessionHasNoErrors()->assertRedirect('/wallpapers/create?date=2026-10-22');
        $this->assertDatabaseCount('api_runs', 1);
        Queue::assertPushed(GenerateWallpaper::class, 1);
        Http::assertNothingSent();
    }

    public static function activeStatuses(): array
    {
        return [['queued'], ['running']];
    }

    public function test_existing_wallpaper_is_rejected_without_dispatching_paid_work(): void
    {
        Wallpaper::factory()->create(['target_date' => '2026-10-22']);
        $this->post('/wallpapers/generate', ['target_date' => '2026-10-22'])->assertSessionHasErrors('api_generation');
        $this->assertDatabaseCount('api_runs', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_unsafe_queue_visibility_timeout_is_rejected_before_dispatch(): void
    {
        config(['queue.connections.database.retry_after' => 90]);
        $this->post('/wallpapers/generate', ['target_date' => '2026-10-22'])->assertSessionHasErrors('api_generation');
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertDatabaseCount('api_runs', 0);
    }

    public function test_job_saves_valid_json_and_image_together_and_both_downloads_are_available(): void
    {
        Wallpaper::factory()->create(['target_date' => '2026-10-21', 'art_style' => '木版画。木目の輪郭。']);
        $payload = Fixtures::currentPayload();
        $payload['art_style'] = '切り絵と水彩の混合技法。紙の重なりと透明なにじみ。';
        $payload['composition'] .= '右側の稜線が画面の内側へ向かって左上に伸びる。';
        $payload['color_wu_xing'] = '左上からの自然光が稜線に銀白の反射を作る。';
        $payload['conclusion'] = $payload['title'].' × '.$payload['art_style'];
        $this->fakeApi($payload);
        $run = $this->start();
        $this->handle($run);
        $wallpaper = Wallpaper::query()->where('target_date', '2026-10-22')->sole();
        $this->assertSame('succeeded', $run->refresh()->status);
        $this->assertNull($run->generation_preview);
        $this->assertSame($payload['kigaku'], $wallpaper->kigaku());
        $this->assertSame($payload['title'], $wallpaper->title);
        $this->assertSame($payload['art_style'], $wallpaper->art_style);
        $this->assertSame('approved', $wallpaper->chosenProposal->status);
        $size = getimagesizefromstring(Storage::disk('local')->get($wallpaper->image_path));
        $this->assertSame([1440, 2560], [$size[0], $size[1]]);
        $this->getJson('/operations/'.$run->id)->assertOk()->assertJsonPath('wallpaper_id', $wallpaper->id);
        $download = $this->get('/wallpapers/'.$wallpaper->id.'/composition-download')->assertOk()
            ->assertDownload('wallpaper-composition-2026-10-22.json');
        $this->assertSame($payload, json_decode($download->streamedContent(), true));
        $this->get('/wallpapers/'.$wallpaper->id.'/download')->assertOk()->assertDownload();
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.openai.com/v1/responses'
            && $request['store'] === false && $request['text']['format']['strict'] === true
            && ! isset($request['text']['format']['schema']['properties']['kigaku']['properties']['candidate_directions']['uniqueItems'])
            && str_contains($request['input'], 'JSONオブジェクトのみ') && ! str_contains($request['input'], '必須の納品手順')
            && str_contains($request['input'], '光を受け止める構図') && str_contains($request['input'], '己巳')
            && str_contains($request['input'], 'recent_art_styles') && str_contains($request['input'], '木版画。木目の輪郭。'));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.openai.com/v1/images/generations'
            && $request['size'] === '1440x2560' && $request['n'] === 1
            && str_contains($request['prompt'], '画風: '.$payload['art_style'])
            && str_contains($request['prompt'], $payload['color_wu_xing'])
            && str_contains($request['prompt'], $payload['composition']) && ! str_contains($request['prompt'], 'ダウンロード'));
        $this->handle($run);
        (new GenerateWallpaper($run->id, '2026-10-22'))->failed(null);
        Http::assertSentCount(2);
        $this->assertSame('succeeded', $run->refresh()->status);
    }

    public function test_invalid_fixed_judgement_never_reaches_image_generation(): void
    {
        $payload = Fixtures::currentPayload();
        $payload['kigaku']['subject_position']['x_percent'] = 30;
        $this->fakeApi($payload);
        $run = $this->start();
        $this->handle($run);
        $this->assertSame('openai_invalid_composition', $run->refresh()->error_code);
        $this->assertNull($run->generation_preview);
        Http::assertSentCount(1);
        $this->assertNothingWasSaved();
    }

    #[DataProvider('invalidImages')]
    public function test_invalid_image_does_not_leave_a_partial_registration(string $encoded): void
    {
        $this->fakeApi(Fixtures::currentPayload(), $encoded);
        $run = $this->start();
        $this->handle($run);
        $this->assertSame('failed', $run->refresh()->status);
        $this->assertNothingWasSaved();
    }

    public static function invalidImages(): array
    {
        return [['%%%'], [base64_encode('not an image')], ['']];
    }

    #[DataProvider('apiFailures')]
    public function test_api_failures_are_not_retried_and_only_safe_error_codes_are_returned(int $status, string $code): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'private-provider-error']], $status)]);
        $run = $this->start();
        $this->handle($run);
        $this->assertSame($code, $run->refresh()->error_code);
        $this->getJson('/operations/'.$run->id)->assertOk()->assertJsonPath('status', 'failed')
            ->assertDontSee('private-provider-error')->assertDontSee('server-only-test-key');
        Http::assertSentCount(1);
        $this->assertNothingWasSaved();
    }

    public static function apiFailures(): array
    {
        return [[401, 'openai_auth_failed'], [429, 'openai_rate_limited'], [500, 'openai_request_failed']];
    }

    #[DataProvider('invalidResponses')]
    public function test_incomplete_refused_or_malformed_responses_never_reach_image_generation(array|string $body, string $code): void
    {
        Http::fake(['api.openai.com/*' => Http::response($body)]);
        $run = $this->start();
        $this->handle($run);
        $this->assertSame($code, $run->refresh()->error_code);
        Http::assertSentCount(1);
        $this->assertNothingWasSaved();
    }

    public static function invalidResponses(): array
    {
        return [
            [['status' => 'incomplete'], 'openai_incomplete_response'],
            [['status' => 'completed', 'output' => [['content' => [['type' => 'refusal']]]]], 'openai_refused'],
            [['status' => 'completed', 'output' => []], 'openai_invalid_response'],
            [['status' => 'completed', 'output' => 'invalid'], 'openai_invalid_response'],
            [['status' => 'completed', 'output' => [['content' => ['invalid']]]], 'openai_invalid_response'],
            ['not-json', 'openai_invalid_response'],
            [str_repeat('x', 2_000_001), 'openai_response_too_large'],
        ];
    }

    public function test_connection_failure_is_not_retried_and_failure_allows_an_explicit_new_attempt(): void
    {
        Http::fake(['api.openai.com/*' => Http::failedConnection()]);
        $run = $this->start();
        $this->handle($run);
        $this->assertSame('openai_connection_failed', $run->refresh()->error_code);
        $this->assertNothingWasSaved();
        $this->post('/wallpapers/generate', ['target_date' => '2026-10-22'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('api_runs', 2);
        Queue::assertPushed(GenerateWallpaper::class, 2);
        $latest = ApiRun::query()->where('status', 'queued')->sole();
        $latest->update(['created_at' => $run->created_at]);
        $this->get('/wallpapers/create?date=2026-10-22')->assertInertia(fn (Assert $page) => $page
            ->where('apiGeneration.id', $latest->id)->where('apiGeneration.status', 'queued'));
    }

    public function test_wallpaper_registered_while_image_is_generating_is_preserved_and_new_image_is_cleaned_up(): void
    {
        $image = base64_encode(UploadedFile::fake()->image('wallpaper.jpg')->get());
        Http::fake(function (Request $request) use ($image) {
            if (str_ends_with($request->url(), '/responses')) {
                return Http::response($this->compositionResponse(Fixtures::currentPayload()));
            }
            Wallpaper::factory()->create(['target_date' => '2026-10-22', 'title' => '手動登録した壁紙']);

            return Http::response(['data' => [['b64_json' => $image]]]);
        });
        $run = $this->start();
        $this->handle($run);
        $this->assertSame('wallpaper_already_exists', $run->refresh()->error_code);
        $this->assertSame('手動登録した壁紙', Wallpaper::query()->sole()->title);
        $this->assertDatabaseCount('composition_proposals', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_art_style_history_updates_during_image_generation_do_not_discard_the_image(): void
    {
        $payload = Fixtures::currentPayload();
        $image = base64_encode(UploadedFile::fake()->image('wallpaper.jpg')->get());
        Http::fake(function (Request $request) use ($payload, $image) {
            if (str_ends_with($request->url(), '/responses')) {
                return Http::response($this->compositionResponse($payload));
            }
            Wallpaper::factory()->create(['target_date' => '2026-10-21', 'art_style' => '木版画']);

            return Http::response(['data' => [['b64_json' => $image]]]);
        });
        $run = $this->start();
        $this->handle($run);

        $this->assertSame('succeeded', $run->refresh()->status);
        $wallpaper = Wallpaper::query()->where('target_date', '2026-10-22')->sole();
        $this->assertSame($payload['art_style'], $wallpaper->art_style);
        $this->assertDatabaseCount('composition_proposals', 1);
        Storage::disk('local')->assertExists($wallpaper->image_path);
        Http::assertSentCount(2);
    }

    public function test_save_failure_rolls_back_the_wallpaper_and_removes_the_normalized_image(): void
    {
        $this->fakeApi(Fixtures::currentPayload());
        $run = $this->start();
        $prompts = Mockery::mock(WallpaperPromptService::class)->makePartial();
        $prompts->shouldReceive('saveProposal')->once()->andThrow(new \RuntimeException('save failed'));
        $this->handle($run, $prompts);
        $this->assertSame('failed', $run->refresh()->status);
        $this->assertNothingWasSaved();
    }

    public function test_art_style_history_updates_before_execution_are_used_by_the_job(): void
    {
        $this->fakeApi(Fixtures::currentPayload());
        $run = $this->start();
        Wallpaper::factory()->create(['target_date' => '2026-10-21', 'art_style' => '木版画']);
        $this->handle($run);

        $this->assertSame('succeeded', $run->refresh()->status);
        $this->assertDatabaseCount('wallpapers', 2);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/responses')
            && str_contains($request['input'], '"art_style": "木版画"'));
        Http::assertSentCount(2);
    }

    public function test_stale_queued_input_stops_before_any_api_request(): void
    {
        $run = $this->start();
        $run->update(['input_hash' => str_repeat('f', 64)]);
        $this->handle($run);
        $this->assertSame('composition_prompt_stale', $run->refresh()->error_code);
        Http::assertNothingSent();
        $this->assertNothingWasSaved();
    }

    private function start(): ApiRun
    {
        $this->post('/wallpapers/generate', ['target_date' => '2026-10-22'])
            ->assertSessionHasNoErrors()->assertRedirect('/wallpapers/create?date=2026-10-22');

        return ApiRun::query()->sole();
    }

    private function handle(ApiRun $run, ?WallpaperPromptService $prompts = null): void
    {
        (new GenerateWallpaper($run->id, '2026-10-22'))->handle(
            app(OpenAiClient::class), $prompts ?? app(WallpaperPromptService::class), app(ImageService::class),
        );
    }

    private function fakeApi(array $payload, ?string $image = null): void
    {
        Http::fake([
            'api.openai.com/v1/responses' => Http::response($this->compositionResponse($payload)),
            'api.openai.com/v1/images/generations' => Http::response([
                'data' => [['b64_json' => $image ?? base64_encode(UploadedFile::fake()->image('wallpaper.jpg')->get())]],
            ]),
        ]);
    }

    private function compositionResponse(array $payload): array
    {
        return ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [[
            'type' => 'output_text', 'text' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]]]]];
    }

    private function assertNothingWasSaved(): void
    {
        $this->assertDatabaseCount('wallpapers', 0);
        $this->assertDatabaseCount('composition_proposals', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
