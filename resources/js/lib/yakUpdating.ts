import { router } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';
import { isPanelFrameUrl } from '@/threads/dock/panelFrame';

/** The deploy replaces Yak right now, so nothing answers. `mayHaveLostAction`: something the person sent went out meanwhile. */
export type YakUpdating = { isLate: boolean; mayHaveLostAction: boolean };

const CHECK_MS = 3000;
const CHECK_TIMEOUT_MS = 10_000;
/** After this long it is probably no normal update any more. */
const LATE_MS = 5 * 60_000;
/** The side panel's frame shows no card of its own: it tells the page around it. */
const FRAME_EVENT = 'yak:updating';

let state: YakUpdating | null = null;
let checkTimer: number | undefined;
let lateTimer: number | undefined;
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
            set(null);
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

window.addEventListener(FRAME_EVENT, (event) => noteYakUpdating((event as CustomEvent<boolean>).detail));

/** An answer had the header that Caddy adds while the deploy replaces Yak. */
export function noteYakUpdating(mayHaveLostAction = actionsInFlight.size > 0): void {
    if (window.parent !== window && isPanelFrameUrl(window.location.href)) {
        window.parent.dispatchEvent(new CustomEvent(FRAME_EVENT, { detail: mayHaveLostAction }));
    }

    if (state !== null) {
        if (mayHaveLostAction && !state.mayHaveLostAction) {
            set({ ...state, mayHaveLostAction });
        }

        return;
    }

    set({ isLate: false, mayHaveLostAction });
    checkTimer = window.setTimeout(() => void checkYakIsBack(), CHECK_MS);
    lateTimer = window.setTimeout(() => {
        if (state !== null) {
            set({ ...state, isLate: true });
        }
    }, LATE_MS);
}

function subscribe(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

export function useYakUpdating(): YakUpdating | null {
    return useSyncExternalStore(subscribe, () => state);
}
