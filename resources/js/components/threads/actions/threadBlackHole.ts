import { router } from '@inertiajs/react';
import {
    BLACK_HOLE,
    blackHoleRadius,
    blackHoleRings,
    coreCollapseKeyframes,
    coreOpenKeyframes,
    ringKeyframes,
    rowKeyframes,
    rowLeaveDelay,
    swallowKeyframes,
} from '@/lib/blackHole';

const SVG = 'http://www.w3.org/2000/svg';

/**
 * A thread's page falling into a black hole as the thread closes. It opens the moment the person confirms the close and
 * plays once; the close then goes on in the background. A close that does not start gives the page back.
 */
export type BlackHole = {
    /**
     * Waits until the page has fallen in, then collapses the core. True once it has; false at once when the black hole
     * was released, or when it gives the page back.
     */
    finish: () => Promise<boolean>;
    /** The close failed: the page comes back out of the hole and the black hole leaves. */
    restore: () => void;
    /** Ends it at once: the page shows again and the black hole leaves. Safe to call more than once. */
    release: () => void;
    /** Whether the person went to another page while it played. */
    hasLeft: () => boolean;
};

const NONE: BlackHole = { finish: () => Promise.resolve(true), restore: () => {}, release: () => {}, hasLeft: () => false };

/** The black hole of each thread that is closing from its own page. */
const active = new Map<string, BlackHole>();

const prefersReducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/** What falls in: the content column of the app, or the page itself in an embed. */
function swallowedElement(): HTMLElement | null {
    return document.querySelector<HTMLElement>('[data-testid="app-content"]')
        ?? document.querySelector<HTMLElement>('[data-testid="thread-header"]')?.parentElement
        ?? null;
}

/**
 * The thread's rows in the thread lists (the sidebar, and the phone's sheet when it is open) leave with the page: they
 * fade and fold away as it falls in. The rows stay hidden a moment after the next page is on screen, which is time
 * enough for the list to fetch again without the thread.
 */
function foldRows(threadId: string): { animations: Animation[]; release: () => void } {
    const rows = [...document.querySelectorAll<HTMLElement>(`[data-testid="thread-row-${CSS.escape(threadId)}"]`)].filter((row) => row.offsetHeight > 0);
    const animations = rows.map((row) => {
        row.style.overflow = 'hidden';

        return row.animate(rowKeyframes(row.offsetHeight), {
            duration: BLACK_HOLE.rowFadeTime + BLACK_HOLE.rowFoldTime,
            delay: rowLeaveDelay(),
            easing: 'cubic-bezier(0.4, 0, 0.2, 1)',
            fill: 'forwards',
        });
    });

    return {
        animations,
        release: () => window.setTimeout(() => {
            animations.forEach((animation) => animation.cancel());
            rows.forEach((row) => row.style.removeProperty('overflow'));
        }, BLACK_HOLE.rowHoldAfter),
    };
}

/**
 * Calls `onLeave` when the person goes to another page: a link or a visit (Inertia's `start`), or Back and Forward
 * (the browser's `popstate`, which Inertia handles without a `start`). A reload of this page's props (a poll, a live
 * event), a prefetch, a request in the background or a form sent from here is not leaving.
 */
function watchLeaving(onLeave: () => void): () => void {
    const startedOn = window.location.pathname + window.location.search;
    const stopStart = router.on('start', (event) => {
        const { url, method, prefetch, async } = event.detail.visit;

        if (method === 'get' && !prefetch && !async && url.pathname + url.search !== startedOn) {
            onLeave();
        }
    });
    window.addEventListener('popstate', onLeave);

    return () => {
        stopStart();
        window.removeEventListener('popstate', onLeave);
    };
}

/** The black hole of a thread closing from its own page, while it plays. */
export function blackHoleOf(threadId: string): BlackHole | null {
    return active.get(threadId) ?? null;
}

/**
 * Opens the black hole: the rings turn, the core opens and the page spirals into it at once, while the thread's row
 * folds out of the sidebar. Everything plays once. Only `transform` and `opacity` move, each on its own HTML layer, so
 * the compositor (the GPU) runs the frames and the main thread stays free. Under reduced motion, in a hidden tab, or
 * with nothing to swallow, nothing plays and every step is done at once.
 */
export function openBlackHole(threadId: string): BlackHole {
    active.get(threadId)?.release();
    const target = swallowedElement();

    if (target === null || document.hidden || prefersReducedMotion() || typeof target.animate !== 'function') {
        // Registered all the same, so the page knows this close leaves by itself.
        const none: BlackHole = { ...NONE, restore: () => none.release(), release: () => active.get(threadId) === none && active.delete(threadId) };
        active.set(threadId, none);

        return none;
    }

    const box = target.getBoundingClientRect();
    const centerX = box.left + box.width / 2;
    const centerY = box.top + box.height / 2;
    const radius = blackHoleRadius(box.width, box.height);

    const overlay = document.createElement('div');
    overlay.className = 'black-hole';
    overlay.setAttribute('aria-hidden', 'true');
    overlay.dataset.testid = 'thread-black-hole';

    // Each ring is its own layer, so its turn and fade run on the compositor; a transform inside one SVG would not.
    const field = document.createElement('div');
    field.className = 'black-hole-rings';
    Object.assign(field.style, { left: `${centerX - radius}px`, top: `${centerY - radius}px`, width: `${radius * 2}px`, height: `${radius * 2}px` });

    const rings = blackHoleRings(radius).map((ring) => {
        const layer = document.createElement('div');
        layer.className = 'black-hole-ring';
        Object.assign(layer.style, { opacity: '0', left: `${radius - ring.extent}px`, top: `${radius - ring.extent}px`, width: `${ring.extent * 2}px`, height: `${ring.extent * 2}px` });
        const svg = document.createElementNS(SVG, 'svg');
        svg.setAttribute('viewBox', `${radius - ring.extent} ${radius - ring.extent} ${ring.extent * 2} ${ring.extent * 2}`);
        const path = document.createElementNS(SVG, 'path');
        path.setAttribute('d', ring.d);
        path.setAttribute('stroke-width', String(ring.width));
        svg.append(path);
        layer.append(svg);
        field.append(layer);

        return { layer, ring };
    });

    const core = document.createElement('div');
    core.className = 'black-hole-core';
    Object.assign(core.style, { left: `${centerX - BLACK_HOLE.coreSize / 2}px`, top: `${centerY - BLACK_HOLE.coreSize / 2}px`, width: `${BLACK_HOLE.coreSize}px`, height: `${BLACK_HOLE.coreSize}px` });

    overlay.append(field, core);
    document.body.append(overlay);

    const originalOrigin = target.style.transformOrigin;
    const originalWillChange = target.style.willChange;
    target.style.transformOrigin = `${centerX - box.left}px ${centerY - box.top}px`;
    target.style.willChange = 'transform, opacity';

    const swallow = target.animate(swallowKeyframes(), {
        duration: BLACK_HOLE.swallowTime,
        delay: BLACK_HOLE.swallowDelay,
        easing: 'cubic-bezier(0.5, 0, 0.75, 0)',
        fill: 'both',
    });
    const animations: Animation[] = [
        swallow,
        ...rings.map(({ layer, ring }) => layer.animate(ringKeyframes(ring.opacity), { duration: BLACK_HOLE.ringTime, delay: ring.delay, iterations: BLACK_HOLE.ringRounds, easing: 'cubic-bezier(0.55, 0.05, 0.7, 0.2)', fill: 'forwards' })),
    ];
    const coreOpen = core.animate(coreOpenKeyframes(), { duration: BLACK_HOLE.coreOpenTime, easing: 'cubic-bezier(0.2, 0.8, 0.3, 1)', fill: 'forwards' });
    animations.push(coreOpen);
    const rows = foldRows(threadId);

    let isReleased = false;
    let isEnding = false;
    let left = false;
    let finishing: Promise<boolean> | null = null;
    let isRestoring = false;

    let stopWatching = () => {};
    const release = () => {
        if (isReleased) {
            return;
        }
        isReleased = true;
        stopWatching();
        animations.forEach((animation) => animation.cancel());
        target.style.transformOrigin = originalOrigin;
        target.style.willChange = originalWillChange;
        overlay.remove();
        rows.release();

        if (active.get(threadId) === blackHole) {
            active.delete(threadId);
        }
    };
    stopWatching = watchLeaving(() => {
        left = true;
        release();
    });

    /** The core swells once and closes, and the rings fade with it. */
    let collapsing: Promise<unknown> | null = null;
    const collapseCore = (): Promise<unknown> => {
        collapsing ??= (() => {
            const collapse = core.animate(coreCollapseKeyframes(), { duration: BLACK_HOLE.collapseTime, easing: 'ease-in', fill: 'forwards' });
            const fade = field.animate([{ opacity: 1 }, { opacity: 0 }], { duration: BLACK_HOLE.collapseTime, fill: 'forwards' });
            animations.push(collapse, fade);

            return Promise.allSettled([collapse.finished, fade.finished]);
        })();

        return collapsing;
    };

    const blackHole: BlackHole = {
        finish: () => {
            finishing ??= (async () => {
                // A cancelled animation rejects `finished`, so a release settles this at once.
                await Promise.allSettled([swallow.finished, ...rows.animations.map((animation) => animation.finished)]);

                if (isReleased || isEnding) {
                    return false;
                }
                isEnding = true;
                // From here the page is on its way out: the visit that follows is not the person leaving.
                stopWatching();
                await collapseCore();

                return !isReleased && !isRestoring;
            })();

            return finishing;
        },
        restore: () => {
            if (isReleased || isRestoring) {
                return;
            }
            isRestoring = true;
            isEnding = true;
            stopWatching();
            // The page plays its fall backwards, quicker, from wherever it is, also once it has fallen in all the way.
            swallow.updatePlaybackRate(-BLACK_HOLE.swallowTime / BLACK_HOLE.restoreTime);
            swallow.play();
            rows.animations.forEach((animation) => animation.reverse());
            void Promise.allSettled([swallow.finished, collapseCore()]).then(release);
        },
        release,
        hasLeft: () => left,
    };
    active.set(threadId, blackHole);

    return blackHole;
}
