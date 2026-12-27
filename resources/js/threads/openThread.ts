import { router } from '@inertiajs/react';
import type { PendingVisit, VisitCallbacks, VisitOptions } from '@inertiajs/core';
import { isEmbedActive } from '@/embed/bridge';
import { isPanelFrameUrl } from '@/threads/dock/panelFrame';
import { ownPane } from '@/threads/window/paneWindow';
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

/** True from the click until the opening page shows. */
let isOpeningPageComing = false;

/** Set by the opening page while it shows. */
let showFailure: (() => void) | null = null;

/** The links that load ahead right now, by the address that was asked, which is all that an error says. */
const loadingAhead = new Map<string, string>();

/** The link that the pointer rests on while another thread still loads. */
let waitingLink: string | null = null;

/** Not in the phone's web view, the frame of the side panel or the window of a pane: there the app or the page around it opens the thread. */
function opensThread(href: string): boolean {
    return isOtherThread(href, window.location.href) && !isPanelFrameUrl(window.location.href) && ownPane() === null && !isEmbedActive();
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
    router.prefetch(
        href,
        // Inertia gives this answer only to a visit with the same options, `onNetworkError` and `onHttpException` included.
        {
            onStart: () => void loadingAhead.set(href.split('#')[0], href),
            onFinish: () => {
                loadingAhead.delete(href.split('#')[0]);
                loadWaitingLink();
            },
            onPrefetched: (response, visit) => {
                // Inertia also shows the answer by itself when the address on screen is the one that was asked, which
                // the opening page already has. Only the click that waits for the answer may show it.
                visit.url = new URL('about:blank');
                // An error page is not kept: the click asks the server again. Inertia stores the answer right after this.
                if (response.status >= 400) {
                    window.setTimeout(() => forget(href));
                }
            },
        },
        { cacheFor: KEPT_FOR },
    );
}

/** A pointer that moves down the list costs the server one thread at a time, not one for every row on the way. */
function loadWaitingLink(): void {
    if (waitingLink === null || loadingAhead.size > 0) {
        return;
    }
    const href = waitingLink;
    waitingLink = null;
    if (opensThread(href)) {
        loadAhead(href);
    }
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
    const href = loadingAhead.get(error.url ?? '');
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
    isOpeningPageComing = false;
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
        waitingLink = null;
        window.clearTimeout(timer);
        if (link !== null) {
            timer = window.setTimeout(() => {
                waitingLink = link.href;
                loadWaitingLink();
            }, REST_MS);
        }
    });
    document.addEventListener('pointerdown', (event) => {
        // A finger that scrolls the list presses its rows too, so a touch loads nothing before it is a tap.
        const link = event.pointerType !== 'touch' && event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey ? threadLink(event) : null;
        if (link !== null) {
            window.clearTimeout(timer);
            waitingLink = null;
            loadAhead(link.href);
        }
    });

    router.on('before', ({ detail }) => {
        const visit: PendingVisit & Partial<VisitCallbacks> = detail.visit;
        // Inertia drops the opening page when a read of the page that is left is answered before it shows. It cancels
        // the reads that run at the click, so one that starts after it ends in the same way.
        if (isOpeningPageComing && visit.async && !visit.prefetch && visit.method === 'get' && window.location.pathname !== awaitedPath) {
            visit.onCancel?.();
            visit.onFinish?.({ ...visit, cancelled: true } as Parameters<VisitCallbacks['onFinish']>[0]);

            return false;
        }
        if (visit.prefetch || visit.async || visit.method !== 'get' || visit.url.pathname === window.location.pathname) {
            return undefined;
        }
        awaitedPath = null;
        isOpeningPageComing = false;
        if (!opensThread(visit.url.href)) {
            return undefined;
        }
        const path = visit.url.pathname;
        awaitedPath = path;
        if (router.getCached(visit.url.href) !== null) {
            return undefined;
        }
        visit.component = OPENING_PAGE;
        // Inertia keeps a once prop, and tells the server that it has it, only when the page props leave it out.
        visit.pageProps = (_, { threadList, nav, ...shared }) => {
            // Set here and not at the click: a visit that a guard stops never gets this far.
            isOpeningPageComing = true;

            return shared;
        };
        // Inertia cannot stop an answer that was loading before the click. One that comes after the person left again,
        // by Back or another link, must not pull them to this thread.
        const loading = router.getPrefetching(visit.url.href);
        if (loading === null) {
            loadHistoryAhead(path);
        } else {
            loading.response = loading.response.then((response) => (awaitedPath === path ? response : new Promise(() => {})));
        }

        return undefined;
    });
    // Back and forward stop the load, so an opening page they return to starts its own.
    window.addEventListener('popstate', () => {
        awaitedPath = null;
        isOpeningPageComing = false;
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
