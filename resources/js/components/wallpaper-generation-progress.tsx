import { Card } from '@/components/ui/card';
import type { Operation } from '@/hooks/use-operation';
import { Clock3, Image, PenTool } from 'lucide-react';

function generationStep({ status, generation_preview: preview }: Operation) {
    if (status === 'queued') return { Icon: Clock3, label: '自動作成の開始待ち' };
    if (!preview) return { Icon: PenTool, label: '構図と壁紙画像を作成中' };
    if (!preview.design) return { Icon: PenTool, label: '構図を作成中' };
    return { Icon: Image, label: '壁紙画像を作成中' };
}

export function WallpaperGenerationProgress({ operation }: { operation: Operation }) {
    const preview = operation.generation_preview;
    const design = preview?.design;
    const { Icon, label } = generationStep(operation);

    return (
        <Card className="overflow-hidden text-sm">
            <p className="bg-accent text-accent-foreground flex items-center gap-2 px-4 py-3 font-semibold" role="status">
                <Icon className="size-4" aria-hidden="true" />
                {label}
            </p>
            {preview && (
                <div className="space-y-3 px-4 pt-3 [overflow-wrap:anywhere]">
                    <div className="flex items-center justify-between gap-3">
                        <div className="space-y-1">
                            <div className="flex flex-wrap items-baseline gap-x-2">
                                {preview.board && <span>吉方位</span>}
                                <strong className="text-primary text-xl">{preview.direction}</strong>
                                {preview.board && (
                                    <span>
                                        {preview.board}・{preview.star}
                                    </span>
                                )}
                            </div>
                            {preview.fallback_reason && <p>{preview.fallback_reason}</p>}
                            <p className="text-muted-foreground flex flex-wrap gap-x-2">
                                <span>主役の位置</span>
                                <span>
                                    左から{preview.subject_position.x_percent}%、上から{preview.subject_position.y_percent}%
                                </span>
                            </p>
                        </div>
                        <div className="bg-muted relative aspect-[9/16] w-8 shrink-0 rounded-md border" aria-hidden="true">
                            <div className="border-foreground/25 h-[30%] border-b border-dashed" />
                            <span
                                className="bg-primary absolute size-2 -translate-x-1/2 -translate-y-1/2 rounded-full"
                                style={{ left: `${preview.subject_position.x_percent}%`, top: `${preview.subject_position.y_percent}%` }}
                            />
                        </div>
                    </div>
                    {design ? (
                        <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-2 border-t pt-3 leading-relaxed whitespace-pre-wrap">
                            <dt className="text-muted-foreground">モチーフ</dt>
                            <dd className="font-medium">{design.motifs.join('、')}</dd>
                            <dt className="text-muted-foreground">画風</dt>
                            <dd>{design.art_style}</dd>
                            <dt className="text-muted-foreground">構図</dt>
                            <dd>
                                <p className="font-medium">{design.title}</p>
                                <p>{design.composition}</p>
                            </dd>
                        </dl>
                    ) : (
                        <div className="space-y-1 border-t pt-3">
                            <p>
                                <span className="mr-2">モチーフ候補</span>
                                {preview.motif_candidates.join('、')}
                            </p>
                            <p className="text-muted-foreground">モチーフ・画風・構図は決まり次第表示します。</p>
                        </div>
                    )}
                    {design && (
                        <details className="space-y-2 leading-relaxed whitespace-pre-wrap">
                            <summary className="text-primary cursor-pointer font-medium">概要と色彩</summary>
                            <p>{design.overview}</p>
                            <p>{design.color_wu_xing}</p>
                        </details>
                    )}
                </div>
            )}
            <p className="text-muted-foreground px-4 py-3">数分かかる場合があります。ページを閉じても処理は続きます。</p>
        </Card>
    );
}
