export type DeviceWidth = 'phone' | 'tablet' | 'desktop';

export type StepStatus = 'pending' | 'active' | 'done';

const WIDTHS: Record<DeviceWidth, number | string> = { phone: 390, tablet: 768, desktop: '100%' };

export function widthFor(device: DeviceWidth): number | string {
    return WIDTHS[device];
}

/**
 * Desktop Safari only: it blocks the third-party cookie the preview handshake needs inside an iframe.
 * iOS Safari keeps the iframe.
 */
export function isDesktopSafari(userAgent: string): boolean {
    return /Macintosh/.test(userAgent) && /Safari/.test(userAgent) && !/Chrome|Chromium|CriOS|FxiOS|Edg|OPR/.test(userAgent);
}

/** Statuses of the three wake steps: wake the sandbox, start the dev server, wait for the app to answer. */
export function stepStatuses(state: string): [StepStatus, StepStatus, StepStatus] {
    switch (state) {
        case 'not_created':
        case 'sandbox_asleep':
        case 'waking_sandbox':
        case 'waiting_for_slot':
            return ['active', 'pending', 'pending'];
        case 'starting_dev_server':
            return ['done', 'active', 'pending'];
        case 'ready':
            return ['done', 'done', 'done'];
        default:
            return ['pending', 'pending', 'pending'];
    }
}

/** True when no turn is about to create the sandbox: the thread waits, such as for an account, or nothing runs in it. */
export function isSandboxHeld(blockedReason: string | null, composerState: string | undefined): boolean {
    return blockedReason !== null || composerState === 'idle' || composerState === 'stopped';
}

/** States that change by themselves, so the panel keeps asking the status endpoint. */
export function isTransitional(state: string): boolean {
    return state === 'not_created' || state === 'sandbox_asleep' || state === 'waking_sandbox' || state === 'starting_dev_server' || state === 'waiting_for_slot';
}

/**
 * The iframe address: the host's origin plus the path. The path may come from a teammate, so control characters (which a URL
 * parser drops, so `/\t/other.test` would read as `//other.test`) are removed first, and an address on another origin
 * falls back to the host's root.
 */
export function addressFor(baseUrl: string, path: string): string {
    // eslint-disable-next-line no-control-regex
    const cleaned = path.replace(/[\u0000-\u001F\u007F]/g, '');
    // Leading slashes collapse to one so `//other.test` cannot leave the preview host.
    const address = new URL(`/${cleaned.replace(/^[/\\]+/, '')}`, baseUrl);

    return address.origin === new URL(baseUrl).origin ? address.toString() : new URL('/', baseUrl).toString();
}

/** No `allow-top-navigation*`: the framed app and its popups cannot navigate the dashboard. */
export const previewSandbox = 'allow-scripts allow-same-origin allow-forms allow-popups allow-modals allow-downloads';

export const previewReferrerPolicy = 'no-referrer';

/** How long after the frame loads the notes script has to say `ready` before notes count as unavailable. */
export const APP_NOTES_READY_MS = 5000;

/** Why notes on the running app cannot be used: desktop Safari shows no frame; otherwise the script did not say ready in time. */
export function appNotesUnavailableReason(input: { isSafari: boolean; isReady: boolean; hasTimedOut: boolean }): 'safari' | 'not_ready' | null {
    if (input.isSafari) {
        return 'safari';
    }

    return !input.isReady && input.hasTimedOut ? 'not_ready' : null;
}

export type PreviewView = 'page' | 'requests';

const VIEW_KEY = 'yak.preview.view.';

/** The view the address asks for (`?view=requests`), else the one remembered for this thread in this browser, else the page. */
export function previewViewFor(search: string, remembered: string | null): PreviewView {
    const asked = new URLSearchParams(search).get('view') ?? remembered;

    return asked === 'requests' ? 'requests' : 'page';
}

export function rememberedPreviewView(threadId: string): string | null {
    try {
        return window.localStorage.getItem(VIEW_KEY + threadId);
    } catch {
        return null;
    }
}

/** Keeps the choice for the thread in the browser and in the address, so that a reload or a shared link shows it again. */
export function rememberPreviewView(threadId: string, view: PreviewView): void {
    try {
        window.localStorage.setItem(VIEW_KEY + threadId, view);
    } catch {
        // Without storage the address still carries the choice.
    }

    const url = new URL(window.location.href);

    if (view === 'requests') {
        url.searchParams.set('view', 'requests');
    } else {
        url.searchParams.delete('view');
    }

    window.history.replaceState(window.history.state, '', `${url.pathname}${url.search}${url.hash}`);
}

const TEXT_PAGE_LANGUAGES: Record<string, string> = { md: 'markdown', markdown: 'markdown', txt: 'plaintext', json: 'json', xml: 'xml', yml: 'yaml', yaml: 'yaml', csv: 'plaintext' };

/** The highlight language of a page whose path names a text file, such as `/pricing.md`; null for a page of the app. Such a page has no HTML, so the notes script never starts in it. */
export function textPageLanguage(path: string): string | null {
    const extension = /\.([a-z]+)$/i.exec(path.split(/[?#]/)[0])?.[1]?.toLowerCase();

    return extension === undefined ? null : (TEXT_PAGE_LANGUAGES[extension] ?? null);
}

/** Text pages larger than this show in the plain frame; highlighting them would stall the page. */
export const TEXT_PAGE_MAX_BYTES = 512 * 1024;
