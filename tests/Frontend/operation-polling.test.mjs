import { router } from '@inertiajs/react';
import assert from 'node:assert/strict';
import test from 'node:test';
import { setImmediate } from 'node:timers/promises';
import { startOperationPolling } from '../../resources/js/hooks/use-operation.ts';

const url = 'https://example.test/lucky_wallpaper/operations/123';

function waitForAbort(signal) {
    return new Promise((_, reject) => signal.addEventListener('abort', () => reject(signal.reason), { once: true }));
}

async function advance(t, milliseconds) {
    t.mock.timers.tick(milliseconds);
    await setImmediate();
}

for (const stage of ['headers', 'body']) {
    test(`a wallpaper poll stalled while reading ${stage} times out after 15 seconds and recovers`, async (t) => {
        t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
        const reload = t.mock.method(router, 'reload', () => {});
        const updates = [];
        const result = { id: '123', status: 'succeeded', wallpaper_id: 42 };
        const request = t.mock.method(globalThis, 'fetch', async () => Response.json(result));
        request.mock.mockImplementationOnce(async (_, { signal }) => {
            if (stage === 'headers') return waitForAbort(signal);
            return { ok: true, json: () => waitForAbort(signal) };
        });
        t.after(startOperationPolling(url, (next) => updates.push(next), false));

        await advance(t, 3000);
        const signal = request.mock.calls[0].arguments[1].signal;
        await advance(t, 14_999);
        assert.equal(request.mock.callCount(), 1);
        assert.equal(signal.aborted, false);
        await advance(t, 1);
        assert.equal(signal.aborted, true);
        assert.deepEqual(updates, []);

        await advance(t, 3000);
        assert.deepEqual(updates, [result]);
        await advance(t, 18_000);
        assert.equal(request.mock.callCount(), 2);
        assert.equal(reload.mock.callCount(), 0);
    });
}

test('leaving the page cancels a pending request and stops polling', async (t) => {
    t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
    const request = t.mock.method(globalThis, 'fetch', (_, { signal }) => waitForAbort(signal));
    const update = t.mock.fn();
    const stop = startOperationPolling(url, update, false);
    await advance(t, 3000);
    stop();
    assert.equal(request.mock.calls[0].arguments[1].signal.aborted, true);
    await advance(t, 30_000);
    assert.equal(request.mock.callCount(), 1);
    assert.equal(update.mock.callCount(), 0);
});

test('Notion polling retries transient errors and reloads once when the job finishes', async (t) => {
    t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
    const reload = t.mock.method(router, 'reload', () => {});
    const updates = [];
    const request = t.mock.method(globalThis, 'fetch', async () => Response.json({ status: 'failed' }));
    request.mock.mockImplementationOnce(async () => {
        throw new Error('offline');
    }, 0);
    request.mock.mockImplementationOnce(async () => new Response(null, { status: 502 }), 1);
    request.mock.mockImplementationOnce(async () => Response.json({ status: 'running' }), 2);
    t.after(startOperationPolling(url, (next) => updates.push(next.status), true));

    for (let i = 0; i < 5; i++) await advance(t, 3000);
    assert.deepEqual(updates, ['running', 'failed']);
    assert.equal(request.mock.callCount(), 4);
    assert.equal(reload.mock.callCount(), 1);
});
