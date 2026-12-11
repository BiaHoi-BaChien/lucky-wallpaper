import { router } from '@inertiajs/react';
import assert from 'node:assert/strict';
import test from 'node:test';
import { initializePrivateHistory } from '../../resources/js/lib/private-history.ts';

function storage() {
    const values = new Map();
    return {
        getItem: (key) => values.get(key) ?? null,
        setItem: (key, value) => values.set(key, value),
        removeItem: (key) => values.delete(key),
    };
}

test('legacy history revalidates and a session change clears signed-in tabs once', (t) => {
    const window = new EventTarget();
    const localStorage = storage();
    const sessionStorage = storage();
    window.location = { reload: t.mock.fn() };
    window.history = {
        state: { page: { component: 'wallpapers/show' } },
        replaceState(state) {
            this.state = state;
        },
    };
    for (const [key, value] of Object.entries({ window, localStorage, sessionStorage })) {
        const original = Object.getOwnPropertyDescriptor(globalThis, key);
        Object.defineProperty(globalThis, key, { configurable: true, value });
        t.after(() => {
            if (original) Object.defineProperty(globalThis, key, original);
            else delete globalThis[key];
        });
    }

    const clearHistory = t.mock.method(router, 'clearHistory', () => {});
    const on = t.mock.method(router, 'on', () => {});
    const privatePage = { props: { auth: { user: { id: 1 } } }, clearHistory: false };
    initializePrivateHistory(privatePage, 'https://example.test/wallpaper');
    assert.deepEqual(window.history.state, {});

    const popstate = (state) => window.dispatchEvent(Object.assign(new Event('popstate'), { state }));
    popstate({ page: new ArrayBuffer(12) });
    assert.equal(window.location.reload.mock.callCount(), 0);
    popstate({ page: privatePage });
    assert.equal(window.location.reload.mock.callCount(), 1);

    const key = 'lucky-wallpaper:/wallpaper:session-generation';
    const storageEvent = () => window.dispatchEvent(Object.assign(new Event('storage'), { key, storageArea: localStorage }));
    localStorage.setItem(key, 'another-tab-logged-out');
    storageEvent();
    storageEvent();
    assert.equal(clearHistory.mock.callCount(), 1);
    assert.equal(window.location.reload.mock.callCount(), 2);
    assert.equal(sessionStorage.getItem(key), null);

    const observeResponse = on.mock.calls[0].arguments[1];
    const observe = (page) => observeResponse({ detail: { page } });
    observe(privatePage);
    assert.equal(sessionStorage.getItem(key), 'another-tab-logged-out');
    const guestPage = { props: { auth: { user: null } }, clearHistory: true };
    observe(guestPage);
    const issuedGeneration = localStorage.getItem(key);
    assert.notEqual(issuedGeneration, 'another-tab-logged-out');
    observe(guestPage);
    assert.equal(localStorage.getItem(key), issuedGeneration);
    assert.equal(sessionStorage.getItem(key), null);
});
