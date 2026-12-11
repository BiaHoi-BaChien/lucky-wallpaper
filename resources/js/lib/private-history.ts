import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';

function hasPlaintextPage(state: { page?: unknown } | null): boolean {
    return state?.page != null && !(state.page instanceof ArrayBuffer);
}

export function initializePrivateHistory(initialPage: Page, appUrl: string): void {
    const key = `lucky-wallpaper:${new URL(appUrl).pathname}:session-generation`;
    const currentGeneration = () => localStorage.getItem(key) ?? '';
    let generation = currentGeneration();
    let signedIn = false;

    function observeServerPage(page: Page): void {
        signedIn = Boolean((page.props.auth as { user?: unknown } | undefined)?.user);
        if (page.clearHistory) {
            // Signal once when a previously authenticated tab receives the guest login page.
            if (sessionStorage.getItem(key) === currentGeneration()) {
                localStorage.setItem(key, crypto.randomUUID());
            }
            sessionStorage.removeItem(key);
            router.clearHistory();
        } else if (signedIn) {
            sessionStorage.setItem(key, currentGeneration());
        }
        generation = currentGeneration();
    }

    function discardCurrentEntry(): void {
        window.history.replaceState({}, '');
    }

    // Inertia accepts plaintext entries from older versions during startup and popstate.
    const previousGeneration = sessionStorage.getItem(key);
    if (previousGeneration !== null && previousGeneration !== generation) {
        router.clearHistory();
        sessionStorage.removeItem(key);
        discardCurrentEntry();
    } else if (hasPlaintextPage(window.history.state) || initialPage.clearHistory) {
        discardCurrentEntry();
    }
    observeServerPage(initialPage);
    router.on('success', (event) => observeServerPage(event.detail.page));

    function sessionChanged(): boolean {
        if (generation === currentGeneration()) return false;
        generation = currentGeneration();
        router.clearHistory();
        sessionStorage.removeItem(key);
        return signedIn;
    }

    function refreshFromServer(): void {
        discardCurrentEntry();
        window.location.reload();
    }

    window.addEventListener('storage', (event) => {
        if (event.storageArea === localStorage && event.key === key && sessionChanged()) refreshFromServer();
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted && sessionChanged()) refreshFromServer();
    });
    window.addEventListener(
        'popstate',
        (event) => {
            if (hasPlaintextPage(event.state) || sessionChanged()) {
                event.stopImmediatePropagation();
                refreshFromServer();
            }
        },
        true,
    );
}
