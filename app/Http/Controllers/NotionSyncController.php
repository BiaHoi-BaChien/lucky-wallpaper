<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessNotionSync;
use App\Models\SyncRun;
use App\Services\NotionClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NotionSyncController extends Controller
{
    public function store(Request $request, NotionClient $notion): RedirectResponse
    {
        if (! $notion->isConfigured()) {
            throw ValidationException::withMessages([
                'restore' => 'NOTION_TOKENが未設定のため、バックアップから復元できません。',
            ]);
        }

        $range = $request->validate([
            'date_from' => ['bail', 'required_with:date_to', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'date_to' => ['bail', 'required_with:date_from', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ], [
            'required_with' => '開始日と終了日を両方入力してください。',
            'date_format' => '日付は年・月・日を正しく入力してください。',
            'date_from.after_or_equal' => '開始日は1000年1月1日以降にしてください。',
            'date_to.after_or_equal' => '終了日は開始日以降にしてください。',
        ]);

        $run = DB::transaction(function () use ($range): SyncRun {
            $active = SyncRun::query()
                ->where('type', 'notion_import')
                ->whereIn('status', ['queued', 'running'])
                ->lockForUpdate()
                ->first();
            if ($active !== null) {
                throw ValidationException::withMessages([
                    'restore' => 'バックアップからの復元は既に実行中です。',
                ]);
            }

            $run = SyncRun::query()->create(['type' => 'notion_import', ...$range]);
            ProcessNotionSync::dispatch($run->id);

            return $run;
        });

        return back()->with('operationId', $run->id);
    }
}
