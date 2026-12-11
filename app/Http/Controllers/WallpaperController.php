<?php

namespace App\Http\Controllers;

use App\Exceptions\ExternalApiException;
use App\Http\Requests\WallpaperFilterRequest;
use App\Models\ApiRun;
use App\Models\Wallpaper;
use App\Services\ImageService;
use App\Services\KigakuPolicy;
use App\Services\NotionClient;
use App\Services\OpenAiClient;
use App\Services\WallpaperDeletionService;
use App\Services\WallpaperImageRestoreService;
use App\Services\WallpaperPromptService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class WallpaperController extends Controller
{
    public function create(Request $request, OpenAiClient $openai, WallpaperPromptService $prompts): Response
    {
        $request->validate(['date' => ['sometimes', 'date_format:Y-m-d']]);
        $defaultDate = CarbonImmutable::now(config('lucky.timezone'))->addDay()->toDateString();
        $selectedDate = $request->string('date')->toString() ?: $defaultDate;
        $existing = Wallpaper::query()->where('target_date', $selectedDate)->first();
        $generation = $existing === null ? ApiRun::query()->where('type', ApiRun::WALLPAPER_GENERATION)
            ->where('input_hash', $prompts->composition($selectedDate, jsonOnly: true)['input_hash'])
            ->latest()->orderByDesc('id')->first() : null;

        return Inertia::render('wallpapers/create', [
            'defaultDate' => $defaultDate,
            'selectedDate' => $selectedDate,
            'existing' => $existing,
            'apiConfigured' => $openai->isConfigured(),
            'apiGeneration' => $generation?->operation(),
        ]);
    }

    public function downloadComposition(Wallpaper $wallpaper): StreamedResponse
    {
        $kigaku = $wallpaper->kigaku();
        abort_unless(($kigaku['policy_version'] ?? null) === KigakuPolicy::VERSION, 404);
        $json = json_encode([
            ...$wallpaper->only(KigakuPolicy::COMPOSITION_FIELDS), 'kigaku' => $kigaku,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        return response()->streamDownload(fn () => print ($json), 'wallpaper-composition-'.$wallpaper->target_date->format('Y-m-d').'.json', [
            'Content-Type' => 'application/json; charset=UTF-8',
        ]);
    }

    public function show(Wallpaper $wallpaper, NotionClient $notion): Response
    {
        $localImageAvailable = $this->hasLocalImage($wallpaper);
        $downloadAvailable = $localImageAvailable || ($wallpaper->canReadNotionImage()
            && $notion->hasWallpaperImage($wallpaper->notion_page_id, $wallpaper->target_date->toDateString()));
        $downloadUnavailableReason = null;
        if (! $downloadAvailable && $wallpaper->notion_page_id !== null) {
            $downloadUnavailableReason = $notion->isConfigured()
                ? 'Notionバックアップの画像を確認できませんでした。Notionページの画像ファイルと接続設定を確認してください。'
                : 'Notionバックアップの画像を確認・ダウンロードするにはNOTION_TOKENの設定が必要です。';
            if ($notion->isConfigured() && ! $wallpaper->canReadNotionImage()) {
                $downloadUnavailableReason = ImageService::BACKUP_INTEGRITY_MESSAGE;
            }
        }

        return Inertia::render('wallpapers/show', [
            'wallpaper' => $wallpaper->load(['proposals' => fn ($query) => $query->orderByDesc('sequence')]),
            'kigaku' => $wallpaper->kigaku(),
            'directionLabel' => KigakuPolicy::GROUPS[KigakuPolicy::group($wallpaper->kigaku())],
            'localImageAvailable' => $localImageAvailable,
            'downloadAvailable' => $downloadAvailable,
            'downloadUnavailableReason' => $downloadUnavailableReason,
            'previousWallpaperId' => Wallpaper::query()
                ->where('target_date', '<', $wallpaper->target_date->toDateString())
                ->orderByDesc('target_date')
                ->value('id'),
            'nextWallpaperId' => Wallpaper::query()
                ->where('target_date', '>', $wallpaper->target_date->toDateString())
                ->orderBy('target_date')
                ->value('id'),
        ]);
    }

    public function index(WallpaperFilterRequest $request): Response
    {
        $filters = $request->validated();

        return Inertia::render('wallpapers/index', [
            'filters' => $filters,
            'directionLabels' => KigakuPolicy::GROUPS,
            'wallpapers' => Wallpaper::query()->filtered($filters)->with('chosenProposal')
                ->orderByDesc('target_date')->paginate(20)->withQueryString()
                ->through(fn (Wallpaper $wallpaper): array => [
                    ...$wallpaper->toArray(),
                    'direction_label' => KigakuPolicy::GROUPS[KigakuPolicy::group($wallpaper->kigaku())],
                ]),
        ]);
    }

    public function destroy(
        Wallpaper $wallpaper,
        WallpaperDeletionService $deletionService,
    ): RedirectResponse {
        try {
            $deletionService->delete($wallpaper);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'delete' => '履歴の削除に失敗しました。ストレージの状態を確認して再試行してください。',
            ]);
        }

        return to_route('wallpapers.index')
            ->with('status', '履歴を削除しました。');
    }

    public function destroyImage(
        Wallpaper $wallpaper,
        WallpaperDeletionService $deletionService,
    ): RedirectResponse {
        try {
            $deleted = $deletionService->deleteImage($wallpaper);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'deleteImage' => '画像ファイルの削除に失敗しました。ストレージの状態を確認して再試行してください。',
            ]);
        }

        return back()->with(
            'status',
            $deleted
                ? '画像ファイルを削除しました。履歴データは保持されています。'
                : '画像ファイルは既に存在しません。履歴データは保持されています。',
        );
    }

    public function restoreImage(
        Wallpaper $wallpaper,
        WallpaperImageRestoreService $restoreService,
    ): RedirectResponse {
        try {
            $restored = $restoreService->restore($wallpaper);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'restoreImage' => 'Notionから画像ファイルを復元できませんでした。Notionバックアップと接続設定を確認して再試行してください。',
            ]);
        }

        return back()->with(
            'status',
            $restored
                ? 'Notionから画像ファイルを復元しました。'
                : '画像ファイルは既にサーバーに存在します。',
        );
    }

    public function download(
        Wallpaper $wallpaper,
        NotionClient $notion,
        ImageService $images,
    ): StreamedResponse|HttpResponse {
        if ($this->hasLocalImage($wallpaper)) {
            return Storage::disk((string) $wallpaper->image_disk)->download(
                (string) $wallpaper->image_path,
                $wallpaper->target_date->format('Y-m-d').'-lucky-wallpaper.jpg',
                ['Content-Type' => 'image/jpeg'],
            );
        }

        return $this->notionImageResponse($wallpaper, $notion, $images, true);
    }

    public function preview(
        Wallpaper $wallpaper,
        NotionClient $notion,
        ImageService $images,
    ): StreamedResponse|HttpResponse {
        if ($this->hasLocalImage($wallpaper)) {
            return Storage::disk((string) $wallpaper->image_disk)->response(
                (string) $wallpaper->image_path,
                $wallpaper->target_date->format('Y-m-d').'-lucky-wallpaper.jpg',
                [
                    'Content-Type' => $wallpaper->image_mime ?: 'image/jpeg',
                    'Cache-Control' => 'private, no-store',
                ],
                'inline',
            );
        }

        return $this->notionImageResponse($wallpaper, $notion, $images, false);
    }

    private function notionImageResponse(
        Wallpaper $wallpaper,
        NotionClient $notion,
        ImageService $images,
        bool $download,
    ): HttpResponse {
        abort_if($wallpaper->notion_page_id === null, 404);
        abort_unless(
            $notion->isConfigured(),
            503,
            'Notionバックアップを利用するにはNOTION_TOKENの設定が必要です。',
        );
        abort_unless($wallpaper->canReadNotionImage(), 409, ImageService::BACKUP_INTEGRITY_MESSAGE);
        try {
            $page = $notion->getWallpaperPage($wallpaper->notion_page_id, $wallpaper->target_date->toDateString());
            $url = $notion->wallpaperFileUrl($page);
            abort_if($url === null, 404);
            $bytes = $images->transcodeToJpeg($images->downloadNotionImage($url, $wallpaper->expectedNotionImageHash()));
        } catch (ExternalApiException $exception) {
            abort_if($exception->errorCode === 'notion_image_integrity_mismatch', 409, ImageService::BACKUP_INTEGRITY_MESSAGE);
            abort(502, 'Notionの画像ファイルを検証できませんでした。');
        }

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => ($download ? 'attachment' : 'inline')
                .'; filename="'.$wallpaper->target_date->format('Y-m-d').'-lucky-wallpaper.jpg"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function hasLocalImage(Wallpaper $wallpaper): bool
    {
        return $wallpaper->image_disk !== null
            && $wallpaper->image_path !== null
            && Storage::disk($wallpaper->image_disk)->exists($wallpaper->image_path);
    }
}
