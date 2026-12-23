import { router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { isEmbedActive } from '@/embed/bridge';
import { isPanelFrameUrl } from '@/threads/dock/panelFrame';
import { threadIdOfUrl } from '@/components/shell/threadUrl';
import { loadFeedAhead } from '@/threads/realtime/loadFeedAhead';
import { isOtherThread } from '@/threads/threadAddress';

/** The page that shows while a thread is on its way. */
export const OPENING_PAGE = 'Threads/Opening';

/** The server leaves the sidebar out of the answer (`HandleInertiaRequests::KEEPS_SIDEBAR_HEADER`): this browser has it, live. */
const headers = () => ({ 'X-Yak-Keeps-Sidebar': '1' });

/** A pointer that only passes over the list rests on no row this long. */
const REST_MS = 75;

/** A thread loaded ahead is loaded again by a hover after 5 seconds, and is never opened when older than 30. The live feed brings what changed since. */
const KEPT_FOR = ['5s', '30s'];

/** The path of the thread that is on its way, until it fails or the person goes elsewhere. */
let awaitedPath: string | null = null;

/** Set by the opening page while it shows. */
let showFailure: (() => void) | null = null;

/** The links loaded ahead by the address that was asked, which is all that an error says. */
const loadedAhead = new Map<string, string>();

/** Not in the phone's web view or the frame of the side panel: there the app or the page around it opens the thread. */
function opensThread(href: string): boolean {
    return isOtherThread(href, window.location.href) && !isPanelFrameUrl(window.location.href) && !isEmbedActive();
}

/** The options of every visit. A visit and the load ahead of it must have the same ones, or Inertia does not match them. */
export function visitOptions(href: string, options: VisitOptions): VisitOptions {
    return (options.method ?? 'get') === 'get' && opensThread(href) ? { headers: { ...options.headers, ...headers() } } : {};
}

function forget(href: string): void {
    router.flush(href, { headers: headers() });
}

function loadHistoryAhead(path: string): void {
    const threadId = threadIdOfUrl(path);
    if (threadId !== null) {
        loadFeedAhead(threadId);
    }
}

function loadAhead(href: string): void {
    loadHistoryAhead(new URL(href).pathname);
    loadedAhead.set(href.split('#')[0], href);
    router.prefetch(
        href,
        // Inertia gives this answer only to a visit with the same options, `onNetworkError` and `onHttpException` included.
        {
            // An answer that arrives when its thread is already open refreshes that page in place.
            replace: true,
            preserveState: true,
            preserveScroll: true,
            // An error page is not kept: the click asks the server again. Inertia stores the answer right after this.
            onPrefetched: (response) => {
                if (response.status >= 400) {
                    window.setTimeout(() => forget(href));
                }
            },
        },
        { cacheFor: KEPT_FOR },
    );
}

/** True when the page on screen is a thread that a visit from another page opened. */
export function wasOpenedHere(): boolean {
    return awaitedPath !== null && awaitedPath === window.location.pathname;
}

/** Tells the opening page that its thread did not load. False when no thread is being opened, so the caller reports the error. */
export function failOpening(): boolean {
    if (showFailure === null) {
        return false;
    }
    awaitedPath = null;
    showFailure();

    return true;
}

/** True for a lost load ahead that nobody has clicked yet, which nobody needs to hear about. */
export function dropLostLoadAhead(error: Error & { url?: string }): boolean {
    const href = loadedAhead.get(error.url ?? '');
    if (href === undefined) {
        return false;
    }
    // Inertia keeps a lost load ahead as "in flight" for good, and a later click would wait for it forever.
    const lost = router.getPrefetching(href, { headers: headers() });
    if (lost !== null) {
        lost.params = { ...lost.params, url: new URL('about:blank') };
    }

    return awaitedPath !== new URL(href).pathname;
}

/** Joins the opening page to its load. Loads the thread itself when nothing does: after Retry, and after back or forward. */
export function watchOpening(onFailure: () => void): () => void {
    showFailure = onFailure;
    if (!wasOpenedHere()) {
        loadOpened();
    }

    return () => {
        showFailure = null;
    };
}

export function loadOpened(): void {
    awaitedPath = window.location.pathname;
    loadHistoryAhead(awaitedPath);
    router.visit(window.location.href, { replace: true });
}

/**
 * Makes every link to a thread open at once: the thread loads while the pointer rests on the link or presses it, and a
 * click that comes before the answer shows the opening page.
 */
export function installThreadOpening(): void {
    let restedOn: Element | null = null;
    let timer = 0;
    const threadLink = (event: Event): HTMLAnchorElement | null => {
        const link = event.target instanceof Element ? event.target.closest<HTMLAnchorElement>('a[href]') : null;

        return link !== null && link.target === '' && opensThread(link.href) ? link : null;
    };

    document.addEventListener('pointerover', (event) => {
        const link = event.pointerType === 'mouse' ? threadLink(event) : null;
        if (link === restedOn) {
            return;
        }
        restedOn = link;
        window.clearTimeout(timer);
        if (link !== null) {
            timer = window.setTimeout(() => loadAhead(link.href), REST_MS);
        }
    });
    document.addEventListener('pointerdown', (event) => {
        // A finger that scrolls the list presses its rows too, so a touch loads nothing before it is a tap.
        const link = event.pointerType !== 'touch' && event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey ? threadLink(event) : null;
        if (link !== null) {
            window.clearTimeout(timer);
            loadAhead(link.href);
        }
    });

    router.on('before', ({ detail: { visit } }) => {
        if (visit.prefetch || visit.async || visit.method !== 'get' || visit.url.pathname === window.location.pathname) {
            return;
        }
        awaitedPath = null;
        if (!opensThread(visit.url.href)) {
            return;
        }
        const path = visit.url.pathname;
        awaitedPath = path;
        if (router.getCached(visit.url.href) !== null) {
            return;
        }
        visit.component = OPENING_PAGE;
        // Inertia keeps a once prop, and tells the server that it has it, only when the page props leave it out.
        visit.pageProps = (_, { threadList, nav, ...shared }) => shared;
        // Inertia cannot stop an answer that was loading before the click. One that comes after the person left again,
        // by Back or another link, must not pull them to this thread.
        const loading = router.getPrefetching(visit.url.href);
        if (loading === null) {
            loadHistoryAhead(path);
        } else {
            loading.response = loading.response.then((response) => (awaitedPath === path ? response : new Promise(() => {})));
        }
    });
    // Back and forward stop the load, so an opening page they return to starts its own.
    window.addEventListener('popstate', () => {
        awaitedPath = null;
    });
    // Coming back to a thread must not show the page from the first visit, with its unread line.
    router.on('success', ({ detail: { page } }) => forget(page.url));
    // An action may have changed a thread that was loaded ahead of it.
    router.on('finish', ({ detail: { visit } }) => {
        if (visit.method !== 'get') {
            router.flushAll();
        }
    });
}
