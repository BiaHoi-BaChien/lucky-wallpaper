import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

export interface Operation {
    id: string;
    type?: string;
    status: 'queued' | 'running' | 'succeeded' | 'failed';
    total?: number;
    processed?: number;
    imported?: number;
    skipped_existing?: number;
    skipped_invalid?: number;
    skipped_empty_body?: number;
    error_code?: string | null;
    retryable?: boolean;
    warnings?: string[] | null;
    wallpaper_id?: number | null;
    generation_preview?: {
        direction: string;
        board: string | null;
        star: string | null;
        subject_position: { x_percent: number; y_percent: number };
        fallback_reason: string | null;
        motif_candidates: string[];
        design: {
            motifs: string[];
            title: string;
            art_style: string;
            overview: string;
            composition: string;
            color_wu_xing: string;
        } | null;
    } | null;
}

export function useOperation(initial?: Operation | null, reloadOnFinish = true) {
    const [operation, setOperation] = useState<Operation | null>(initial ?? null);
    const operationId = operation?.id;
    const operationStatus = operation?.status;

    useEffect(() => {
        if (initial && initial.id !== operationId) {
            setOperation(initial);
        }
    }, [initial, operationId]);

    useEffect(() => {
        if (!operationId || !operationStatus || !['queued', 'running'].includes(operationStatus)) {
            return;
        }

        return startOperationPolling(route('operations.show', { id: operationId }), setOperation, reloadOnFinish);
    }, [operationId, operationStatus, reloadOnFinish]);

    return { operation, setOperation };
}

export function startOperationPolling(url: string, onUpdate: (operation: Operation) => void, reloadOnFinish: boolean) {
    let pending: AbortController | undefined;
    const timer = setInterval(async () => {
        // A slow poll must not overwrite a more recent generation step.
        if (pending) return;
        const controller = new AbortController();
        pending = controller;
        // Bound both the wait for headers and the response body read.
        const timeout = setTimeout(() => controller.abort(), 15_000);
        try {
            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!response.ok) return;
            const next = (await response.json()) as Operation;
            if (controller.signal.aborted) return;
            onUpdate(next);
            if (['succeeded', 'failed'].includes(next.status)) {
                clearInterval(timer);
                if (reloadOnFinish) router.reload();
            }
        } catch {
            // Keep polling after a temporary network interruption.
        } finally {
            clearTimeout(timeout);
            pending = undefined;
        }
    }, 3000);

    return () => {
        clearInterval(timer);
        pending?.abort();
    };
}
