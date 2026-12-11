import '../css/app.css';

import { ScrollToTopButton } from '@/components/scroll-to-top-button';
import { initializePrivateHistory } from '@/lib/private-history';
import type { Page } from '@inertiajs/core';
import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { route as routeFn } from 'ziggy-js';
import { initializeTheme } from './hooks/use-appearance';

declare global {
    const route: typeof routeFn;
}

const container = document.getElementById('app')!;
const initialPage: Page = JSON.parse(container.dataset.page!);
initializePrivateHistory(initialPage, route('home'));
delete container.dataset.page;

createInertiaApp({
    page: initialPage,
    title: (title) => `${title} - 金運壁紙`,
    resolve: (name) => resolvePageComponent(`./pages/${name}.tsx`, import.meta.glob('./pages/**/*.tsx')),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(
            <>
                <App {...props} />
                <ScrollToTopButton />
            </>,
        );
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on load...
initializeTheme();
