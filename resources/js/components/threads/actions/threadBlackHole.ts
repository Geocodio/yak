import { BLACK_HOLE, blackHoleDuration, blackHoleRadius, blackHoleRings, coreKeyframes, ringKeyframes, swallowKeyframes } from '@/lib/blackHole';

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
 * Plays the close of a thread: the page spirals into a black hole of contour
 * rings. Resolves when the core has closed, with a release that shows the page
 * again; call it once the next page is on screen, because the thread page can
 * stay mounted when the close leads to its parent thread. Under reduced motion,
 * in a hidden tab, or with nothing to swallow, it resolves at once.
 */
export async function swallowThread(): Promise<BlackHoleRelease> {
    const target = swallowedElement();

    if (target === null || document.hidden || prefersReducedMotion() || typeof target.animate !== 'function') {
        return () => {};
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

    let isReleased = false;
    const release: BlackHoleRelease = () => {
        if (isReleased) {
            return;
        }
        isReleased = true;
        animations.forEach((animation) => animation.cancel());
        target.style.transformOrigin = originalOrigin;
        overlay.remove();
    };

    // A cancelled animation rejects `finished`; the close goes on either way.
    await Promise.allSettled(animations.map((animation) => animation.finished));

    return release;
}
