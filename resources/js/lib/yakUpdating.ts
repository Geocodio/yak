import { router } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';
import { holdForLostActionWarning, noteNewVersion } from '@/lib/useNewVersion';
import { isPanelFrameUrl } from '@/threads/dock/panelFrame';

/**
 * The deploy replaces Yak right now, so nothing answers. `mayHaveLostAction`: something the person sent went out meanwhile.
 * `isBack`: Yak answers again, and only that warning is left until the person dismisses it.
 */
export type YakUpdating = { isLate: boolean; mayHaveLostAction: boolean; isBack: boolean };

const CHECK_MS = 3000;
const CHECK_TIMEOUT_MS = 10_000;
/** After this long it is probably no normal update any more. */
const LATE_MS = 5 * 60_000;
/** The side panel's frame shows no card of its own: it tells the page around it. */
const FRAME_EVENT = 'yak:updating';

let state: YakUpdating | null = null;
let checkTimer: number | undefined;
let lateTimer: number | undefined;
/** The browser never asks again for a script that failed, so its page opens only after a reload. */
let hasMissedScript = false;
const actionsInFlight = new Set<string>();
const listeners = new Set<() => void>();

router.on('start', ({ detail: { visit } }) => {
    if (visit.method !== 'get') {
        actionsInFlight.add(visit.id);
    }
});
router.on('finish', ({ detail: { visit } }) => void actionsInFlight.delete(visit.id));

function set(next: YakUpdating | null): void {
    state = next;
    holdForLostActionWarning(next?.mayHaveLostAction ?? false);
    listeners.forEach((listener) => listener());
}

/** Asks now whether Yak is back, and again every few seconds until it is. */
export async function checkYakIsBack(): Promise<void> {
    window.clearTimeout(checkTimer);

    try {
        const response = await fetch('/up', { cache: 'no-store', signal: AbortSignal.timeout(CHECK_TIMEOUT_MS) });

        if (response.ok) {
            window.clearTimeout(checkTimer);
            window.clearTimeout(lateTimer);
            set(state?.mayHaveLostAction ? { isLate: false, mayHaveLostAction: true, isBack: true } : null);

            if (hasMissedScript) {
                noteNewVersion();

                return;
            }

            // Also how the page learns that it is on an old version: the new version card takes over.
            router.reload({ only: ['yakUpdate'] });

            return;
        }
    } catch {
        // No answer yet: the next check asks again.
    }

    window.clearTimeout(checkTimer);
    checkTimer = window.setTimeout(() => void checkYakIsBack(), CHECK_MS);
}

export function dismissYakIsBack(): void {
    if (state?.isBack) {
        set(null);
    }
}

window.addEventListener(FRAME_EVENT, (event) => noteYakUpdating((event as CustomEvent<boolean>).detail));

/** An answer had the header that Caddy adds while the deploy replaces Yak. */
export function noteYakUpdating(mayHaveLostAction = actionsInFlight.size > 0): void {
    if (window.parent !== window && isPanelFrameUrl(window.location.href)) {
        window.parent.dispatchEvent(new CustomEvent(FRAME_EVENT, { detail: mayHaveLostAction }));
        // The page around it shows the warning, and only there can the person dismiss it.
        mayHaveLostAction = false;
    }

    if (state !== null && !state.isBack) {
        if (mayHaveLostAction && !state.mayHaveLostAction) {
            set({ ...state, mayHaveLostAction });
        }

        return;
    }

    set({ isLate: false, mayHaveLostAction: mayHaveLostAction || state !== null, isBack: false });
    checkTimer = window.setTimeout(() => void checkYakIsBack(), CHECK_MS);
    lateTimer = window.setTimeout(() => {
        if (state !== null) {
            set({ ...state, isLate: true });
        }
    }, LATE_MS);
}

// The script of another page did not load. That failure says nothing about the answer, so ask for one that does.
window.addEventListener('vite:preloadError', () => {
    fetch('/up', { cache: 'no-store', signal: AbortSignal.timeout(CHECK_TIMEOUT_MS) }).then(
        (response) => {
            if (response.headers.has('X-Yak-Updating')) {
                hasMissedScript = true;
                noteYakUpdating();
            }
        },
        // No answer at all is the network, not an update.
        () => undefined,
    );
});

function subscribe(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

export function useYakUpdating(): YakUpdating | null {
    return useSyncExternalStore(subscribe, () => state);
}
