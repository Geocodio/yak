import { router } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';
import { latest as latestChangelogEntry } from '@/routes/changelog';
import { holdsCardDrafts } from '@/components/threads/cards/useCardDraft';
import { hasMutationsInFlight } from '@/threads/realtime/useRefreshThreadProps';
import { AUTO_RELOAD_WINDOW_MS, AUTO_RELOADED_AT_KEY, holdsUnsavedWork, nextNewVersionAction, RELOAD_STALL_MS, RELOADED_KEY, type NewVersionEvent, type NewVersionState } from './newVersion';

export type LatestChangelogEntry = { title: string; url: string };

/** The card waits a moment, so it never lands in the middle of what changed on the page. */
const ARRIVE_DELAY_MS = 600;
const LATEST_TIMEOUT_MS = 3000;
const IDLE_CHECK_MS = 300;
/** The note of a reload that the person asked for is said on the page it loaded, or not at all. */
const LATEST_NOTE_MS = 5000;

let state: NewVersionState = 'none';
let latest: LatestChangelogEntry | null = null;
let isNoting = false;
let syncVisitsInFlight = 0;
let latestVersionNotedAt: number | null = null;
let hasLostActionWarning = false;
const listeners = new Set<() => void>();

// A visit that the person started loads the whole new page by itself when the version changed; only a reload in the
// background is left on the old version.
router.on('start', (event) => {
    if (!event.detail.visit.async) {
        syncVisitsInFlight++;
    }
});
router.on('finish', (event) => {
    if (!event.detail.visit.async) {
        syncVisitsInFlight--;
    }
});

document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') {
        dispatch('hidden');
    }
});

function hasAutoReloadedRecently(): boolean {
    return Date.now() - Number(sessionStorage.getItem(AUTO_RELOADED_AT_KEY) ?? 0) < AUTO_RELOAD_WINDOW_MS;
}

/** A warning that an action may be lost holds the page until the person has read it, also before React has drawn it. */
export function holdForLostActionWarning(isWarning: boolean): void {
    hasLostActionWarning = isWarning;
}

/** True while a page load would lose something the person made on this page, or a warning about it. */
export function hasUnsavedText(): boolean {
    if (hasLostActionWarning || holdsCardDrafts()) {
        return true;
    }

    const fields = Array.from(document.querySelectorAll<HTMLElement>('input, textarea, [contenteditable]:not([contenteditable="false"])')).map((element) => ({
        tagName: element.tagName,
        type: element instanceof HTMLInputElement ? element.type : '',
        value: element instanceof HTMLInputElement || element instanceof HTMLTextAreaElement ? element.value : '',
        text: element.textContent ?? '',
        isContentEditable: element.isContentEditable,
        isInThreadComposer: element.closest('[data-testid="thread-composer"]') !== null,
    }));

    return holdsUnsavedWork(fields, document.querySelector('[data-testid="thread-composer"] [data-testid="draft-attachment"]') !== null);
}

function dispatch(event: NewVersionEvent): void {
    const next = nextNewVersionAction({ state, event, isHidden: document.visibilityState === 'hidden', hasMutationsInFlight: hasMutationsInFlight(), hasAutoReloadedRecently: hasAutoReloadedRecently(), hasUnsavedText: hasUnsavedText() });

    if (next.state !== state) {
        state = next.state;
        listeners.forEach((listener) => listener());
    }

    if (next.reload !== 'no') {
        sessionStorage.setItem(event === 'reload' ? RELOADED_KEY : AUTO_RELOADED_AT_KEY, String(Date.now()));
        reloadWhenIdle();
    }
}

/** Reloads once no save is running, so the save's answer is not lost. */
function reloadWhenIdle(): void {
    if (hasMutationsInFlight()) {
        window.setTimeout(reloadWhenIdle, IDLE_CHECK_MS);

        return;
    }

    window.location.reload();
    window.setTimeout(() => dispatch('reload-stalled'), RELOAD_STALL_MS);
}

async function fetchLatest(): Promise<LatestChangelogEntry | null> {
    try {
        const response = await fetch(latestChangelogEntry.url(), { headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(LATEST_TIMEOUT_MS) });
        const entry = response.ok ? ((await response.json()) as Partial<LatestChangelogEntry>) : null;

        return typeof entry?.title === 'string' && typeof entry.url === 'string' ? { title: entry.title, url: entry.url } : null;
    } catch {
        return null;
    }
}

/** Inertia saw a new version of Yak in the answer to a reload in the background. */
export function noteNewVersion(): void {
    if (state !== 'none' || isNoting || syncVisitsInFlight > 0) {
        return;
    }

    // A hidden tab that reloads at once has no card to fill; one that shows the card names the new feature like a visible one.
    if (document.visibilityState === 'hidden' && !hasAutoReloadedRecently() && !hasUnsavedText()) {
        dispatch('version-changed');

        return;
    }

    isNoting = true;
    void Promise.all([fetchLatest(), new Promise((resolve) => window.setTimeout(resolve, ARRIVE_DELAY_MS))]).then(([entry]) => {
        latest = entry;
        isNoting = false;
        dispatch('version-changed');
    });
}

function subscribe(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

export function useNewVersion(): { state: NewVersionState; latest: LatestChangelogEntry | null; later(): void; reload(): void } {
    return {
        state: useSyncExternalStore(subscribe, () => state),
        latest,
        later: () => dispatch('later'),
        reload: () => dispatch('reload'),
    };
}

/** Called once at boot: a reload that the person asked for has just loaded this page. */
export function takeReloadedForVersion(): void {
    if (sessionStorage.getItem(RELOADED_KEY) !== null) {
        sessionStorage.removeItem(RELOADED_KEY);
        latestVersionNotedAt = Date.now();
    }
}

/** True once, on the page that a requested reload loaded, so that it says it is on the latest version. */
export function takeLatestVersionNote(): boolean {
    const isFresh = latestVersionNotedAt !== null && Date.now() - latestVersionNotedAt < LATEST_NOTE_MS;
    latestVersionNotedAt = null;

    return isFresh;
}
