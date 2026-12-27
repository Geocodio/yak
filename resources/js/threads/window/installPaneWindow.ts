import { router } from '@inertiajs/react';
import { phoneApp } from '@/lib/phoneApp';
import { ownPane, pathThatLeaves } from '@/threads/window/paneWindow';

/** Keeps the window of a pane on its thread: whatever goes to another page of Yak opens in the main window. */
export function installPaneWindow(): void {
    const app = phoneApp();
    if (ownPane() === null || app === null) {
        return;
    }

    const opensInMain = (href: string): boolean => {
        const path = pathThatLeaves(href, window.location.href);
        if (path !== null) {
            app.post({ type: 'openInMain', path });
        }

        return path !== null;
    };

    // Capture, so a link that a component handles itself goes to the main window too.
    document.addEventListener(
        'click',
        (event) => {
            const link = event.target instanceof Element ? event.target.closest<HTMLAnchorElement>('a[href]') : null;
            if (link !== null && event.button === 0 && link.target !== '_blank' && !link.hasAttribute('download') && opensInMain(link.href)) {
                event.preventDefault();
                event.stopPropagation();
            }
        },
        true,
    );
    router.on('before', ({ detail: { visit } }) => (visit.method === 'get' && !visit.prefetch && opensInMain(visit.url.href) ? false : undefined));
}
