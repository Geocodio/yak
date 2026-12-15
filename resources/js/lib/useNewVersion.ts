import { router } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';
import { latest as latestChangelogEntry } from '@/routes/changelog';
import { hasMutationsInFlight } from '@/threads/realtime/useRefreshThreadProps';
import { nextNewVersionAction, RELOADED_KEY, type NewVersionEvent, type NewVersionState } from './newVersion';

export type LatestChangelogEntry = { title: string; url: string };

/** The card waits a moment, so it never lands in the middle of what changed on the page. */
const ARRIVE_DELAY_MS = 600;
const LATEST_TIMEOUT_MS = 3000;
const IDLE_CHECK_MS = 300;

let state: NewVersionState = 'none';
let latest: LatestChangelogEntry | null = null;
let isNoting = false;
let syncVisitsInFlight = 0;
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

function dispatch(event: NewVersionEvent): void {
    const next = nextNewVersionAction({ state, event, isHidden: document.visibilityState === 'hidden', hasMutationsInFlight: hasMutationsInFlight() });

    if (next.state !== state) {
        state = next.state;
        listeners.forEach((listener) => listener());
    }

    if (next.reload !== 'no') {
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

    if (document.visibilityState === 'hidden') {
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
        reload: () => {
            if (state === 'card' || state === 'pill') {
                sessionStorage.setItem(RELOADED_KEY, '1');
            }
            dispatch('reload');
        },
    };
}
