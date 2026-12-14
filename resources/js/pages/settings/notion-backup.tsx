import HeadingSmall from '@/components/heading-small';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Operation, useOperation } from '@/hooks/use-operation';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { SharedData, type BreadcrumbItem } from '@/types';
import { Head, useForm, usePage } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { FormEvent, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Notionバックアップ',
        href: route('notion-backup.index'),
    },
];

export default function NotionBackup({ latestRestore }: { latestRestore: Operation | null }) {
    const { integrations, errors } = usePage<SharedData & { errors: { restore?: string } }>().props;
    const { operation } = useOperation(latestRestore);
    const [useRange, setUseRange] = useState(false);
    const restore = useForm({ date_from: '', date_to: '' });
    const configured = integrations.notion.configured;
    const active = operation && ['queued', 'running'].includes(operation.status);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        restore.transform((data) => (useRange ? data : {}));
        restore.post(route('notion-syncs.store'), { preserveScroll: true });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Notionバックアップ" />

            <SettingsLayout>
                <div className="space-y-6">
                    <HeadingSmall title="Notionバックアップ" description="実績情報のバックアップと復元を管理します。" />

                    {configured ? (
                        <Alert>
                            <AlertTitle>Notionバックアップは利用可能です。</AlertTitle>
                            <AlertDescription>実績登録時に実績情報と画像をNotionへバックアップします。</AlertDescription>
                        </Alert>
                    ) : (
                        <Alert variant="warning">
                            <AlertTitle>Notionバックアップは未設定です。</AlertTitle>
                            <AlertDescription>
                                NOTION_TOKENが未設定です。バックアップと復元は利用できませんが、通常のサーバー機能は利用できます。
                            </AlertDescription>
                        </Alert>
                    )}

                    <div className="space-y-4">
                        <HeadingSmall
                            title="バックアップから実績情報を復元"
                            description="Notionバックアップの更新分を確認し、サーバーに未登録の実績情報を復元します。既存実績は上書きしません。"
                        />
                        <form onSubmit={submit} className="space-y-3">
                            <div className="flex items-center gap-2">
                                <Checkbox id="use_range" checked={useRange} onCheckedChange={(checked) => setUseRange(checked === true)} />
                                <Label htmlFor="use_range">実績の日付を指定して復元する</Label>
                            </div>
                            {useRange && (
                                <>
                                    <p className="text-muted-foreground text-sm">
                                        前回の復元日時にかかわらず、開始日から終了日までの実績を確認します。通常の復元に使う前回成功日時は更新しません。
                                    </p>
                                    <div className="grid gap-3 sm:grid-cols-2">
                                        {(['date_from', 'date_to'] as const).map((field) => (
                                            <div key={field} className="grid gap-2">
                                                <Label htmlFor={field}>{field === 'date_from' ? '開始日' : '終了日'}</Label>
                                                <Input
                                                    id={field}
                                                    type="date"
                                                    min={field === 'date_to' && restore.data.date_from ? restore.data.date_from : '1000-01-01'}
                                                    max="9999-12-31"
                                                    value={restore.data[field]}
                                                    onChange={(e) => restore.setData(field, e.target.value)}
                                                    required
                                                />
                                                <InputError message={restore.errors[field]} />
                                            </div>
                                        ))}
                                    </div>
                                </>
                            )}
                            <Button disabled={!configured || Boolean(active) || restore.processing}>
                                {active && <LoaderCircle className="size-4 animate-spin" />}
                                {active ? '復元中' : useRange ? '指定した期間を復元' : 'バックアップから復元'}
                            </Button>
                        </form>
                        <InputError message={errors.restore} />
                        {operation && (
                            <div className="bg-muted space-y-1 rounded-lg p-4 text-sm">
                                <p>
                                    状態: <strong>{operation.status}</strong>
                                </p>
                                <p>
                                    進捗: {operation.processed ?? 0} / {operation.total ?? 0}
                                </p>
                                <p>
                                    復元 {operation.imported ?? 0}・既存 {operation.skipped_existing ?? 0}・入力不備／本文上限{' '}
                                    {operation.skipped_invalid ?? 0}
                                    ・本文空 {operation.skipped_empty_body ?? 0}
                                </p>
                                {operation.error_code && (
                                    <p className="text-red-600 dark:text-red-400">
                                        {operation.error_code === 'notion_sync_limit_exceeded'
                                            ? '復元の処理上限に達しました。「実績の日付を指定して復元する」を選び、短い期間に分けて復元してください。'
                                            : `エラー: ${operation.error_code}`}
                                    </p>
                                )}
                                {operation.warnings?.map((warning) => (
                                    <p key={warning} className="text-amber-700 dark:text-amber-300">
                                        警告: {warning}
                                    </p>
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
