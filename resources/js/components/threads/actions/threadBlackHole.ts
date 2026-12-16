import { BLACK_HOLE, blackHoleDuration, blackHoleRadius, blackHoleRings, coreKeyframes, ringKeyframes, rowKeyframes, rowLeaveDelay, swallowKeyframes } from '@/lib/blackHole';

const SVG = 'http://www.w3.org/2000/svg';

/** Puts things back: the page shows again and the black hole leaves. Safe to call more than once. */
export type BlackHoleRelease = () => void;

const prefersReducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/** What falls in: the content column of the app, or the page itself in an embed. */
function swallowedElement(): HTMLElement | null {
    return document.querySelector<HTMLElement>('[data-testid="app-content"]')
        ?? document.querySelector<HTMLElement>('[data-testid="thread-header"]')?.parentElement
        ?? null;
}

/**
 * The thread's rows in the thread lists (the sidebar, and the phone's sheet when it is open) leave with the page: they
 * fade and fold away as the core closes, so the list closes the gap before it drops the thread. The rows stay hidden a
 * moment after the next page is on screen, which is time enough for the list to fetch again without the thread.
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

/** A black hole on screen: `done` settles when it has played out, or at once when `release` cuts it short. */
export type BlackHole = { done: Promise<void>; release: BlackHoleRelease };

/**
 * Plays the close of a thread: the page spirals into a black hole of contour
 * rings while the thread's row leaves the sidebar. `release` shows the page
 * again; call it once the next page is on screen, because the thread page can
 * stay mounted when the close leads to its parent thread, or earlier to stop the
 * black hole halfway. Under reduced motion, in a hidden tab, or with nothing to
 * swallow, it is done at once.
 */
export function swallowThread(threadId: string): BlackHole {
    const target = swallowedElement();

    if (target === null || document.hidden || prefersReducedMotion() || typeof target.animate !== 'function') {
        return { done: Promise.resolve(), release: () => {} };
    }

    const box = target.getBoundingClientRect();
    const centerX = box.left + box.width / 2;
    const centerY = box.top + box.height / 2;
    const radius = blackHoleRadius(box.width, box.height);

    const overlay = document.createElement('div');
    overlay.className = 'black-hole';
    overlay.setAttribute('aria-hidden', 'true');
    overlay.dataset.testid = 'thread-black-hole';

    const svg = document.createElementNS(SVG, 'svg');
    svg.setAttribute('class', 'black-hole-rings');
    svg.setAttribute('viewBox', `0 0 ${radius * 2} ${radius * 2}`);
    Object.assign(svg.style, { left: `${centerX - radius}px`, top: `${centerY - radius}px`, width: `${radius * 2}px`, height: `${radius * 2}px` });

    const rings = blackHoleRings(radius).map((ring) => {
        const path = document.createElementNS(SVG, 'path');
        path.setAttribute('d', ring.d);
        path.setAttribute('stroke-width', String(ring.width));
        path.style.opacity = '0';
        svg.append(path);

        return { path, ring };
    });

    const core = document.createElement('div');
    core.className = 'black-hole-core';
    Object.assign(core.style, { left: `${centerX - BLACK_HOLE.coreSize / 2}px`, top: `${centerY - BLACK_HOLE.coreSize / 2}px`, width: `${BLACK_HOLE.coreSize}px`, height: `${BLACK_HOLE.coreSize}px` });

    overlay.append(svg, core);
    document.body.append(overlay);

    const total = blackHoleDuration();
    const originalOrigin = target.style.transformOrigin;
    target.style.transformOrigin = `${centerX - box.left}px ${centerY - box.top}px`;

    const swallow = target.animate(swallowKeyframes(), {
        duration: BLACK_HOLE.swallowTime,
        delay: BLACK_HOLE.swallowDelay,
        easing: 'cubic-bezier(0.5, 0, 0.75, 0)',
        fill: 'both',
    });
    const animations = [
        swallow,
        ...rings.map(({ path, ring }) => path.animate(ringKeyframes(ring.opacity), { duration: BLACK_HOLE.ringTime, delay: ring.delay, easing: 'cubic-bezier(0.55, 0.05, 0.7, 0.2)', fill: 'forwards' })),
        core.animate(coreKeyframes(), { duration: total, easing: 'ease-in-out', fill: 'forwards' }),
    ];
    const rows = foldRows(threadId);

    let isReleased = false;
    const release: BlackHoleRelease = () => {
        if (isReleased) {
            return;
        }
        isReleased = true;
        animations.forEach((animation) => animation.cancel());
        target.style.transformOrigin = originalOrigin;
        overlay.remove();
        rows.release();
    };

    // A cancelled animation rejects `finished`, so a release settles `done` at once.
    const done = Promise.allSettled([...animations, ...rows.animations].map((animation) => animation.finished)).then(() => undefined);

    return { done, release };
}
