import confetti from 'canvas-confetti';

const COLORS = ['#4DA841', '#e990a4', '#488DD2', '#FF9763', '#f2d12e', '#ec483c'];

/** Where the cannon stands, as a share of the window. */
export type ConfettiOrigin = { x: number; y: number };

export type ConfettiShot = { particleCount: number; angle: number; spread: number; startVelocity: number; decay: number; gravity: number; ticks: number; scalar: number; drift?: number; origin: ConfettiOrigin };

export function originOf(element: Element | null): ConfettiOrigin | null {
    if (element === null) {
        return null;
    }

    const box = element.getBoundingClientRect();

    return { x: (box.left + box.width / 2) / window.innerWidth, y: (box.top + box.height / 2) / window.innerHeight };
}

/**
 * The shots that fill the whole window: a cannon in each bottom corner that reaches across to the far side, a rain from
 * the top edge over the full width, and a burst from the Merge button. The corner cannons shoot harder on a taller
 * window, so they always reach the top.
 */
export function mergeConfettiShots(origin: ConfettiOrigin | null, viewportHeight: number): ConfettiShot[] {
    const reach = Math.min(95, Math.max(50, viewportHeight * 0.075));
    const base = { decay: 0.92, gravity: 1, ticks: 260, scalar: 1.2 };
    const rain = { ...base, particleCount: 45, angle: 270, spread: 140, startVelocity: 18, decay: 0.94, gravity: 0.8, ticks: 320 };

    return [
        { ...base, particleCount: 90, angle: 60, spread: 55, startVelocity: reach, origin: { x: 0, y: 1 } },
        { ...base, particleCount: 90, angle: 120, spread: 55, startVelocity: reach, origin: { x: 1, y: 1 } },
        { ...rain, origin: { x: 0.2, y: -0.05 }, drift: 0.4 },
        { ...rain, origin: { x: 0.5, y: -0.05 } },
        { ...rain, origin: { x: 0.8, y: -0.05 }, drift: -0.4 },
        { ...base, particleCount: 60, angle: 225, spread: 110, startVelocity: 40, origin: origin ?? { x: 0.93, y: 0.05 } },
    ];
}

/** The canvas of the confetti in flight: a second merge adds to it instead of starting another. */
/** The pull requests this page celebrated already. */
const celebrated = new Set<string>();

let live: { cannon: confetti.CreateTypes; canvas: HTMLCanvasElement; flights: number } | null = null;

/**
 * Confetti in Geocodio's shapes and colours over the whole window, on a canvas that covers the page and leaves with the
 * last piece. It is drawn in a worker where the browser can (an offscreen canvas), so the page that opens underneath
 * does not slow it down. Nothing is drawn, and no canvas is made, when the system asks for reduced motion.
 */
export function fireMergeConfetti(origin: ConfettiOrigin | null, urls: (string | null | undefined)[] = []): void {
    const known = urls.filter((url): url is string => typeof url === 'string');

    // A merge made in Yak and the page hearing of it are one celebration, whichever comes first.
    if (known.length > 0 && known.every((url) => celebrated.has(url))) {
        return;
    }

    known.forEach((url) => celebrated.add(url));

    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return;
    }

    if (live === null) {
        const canvas = document.createElement('canvas');
        canvas.setAttribute('aria-hidden', 'true');
        canvas.dataset.testid = 'merge-confetti';
        canvas.style.cssText = 'position:fixed;inset:0;width:100%;height:100%;pointer-events:none;z-index:2147483000';
        document.body.append(canvas);
        const canUseWorker = typeof Worker === 'function' && typeof canvas.transferControlToOffscreen === 'function';
        const cannon = confetti.create(canvas, { resize: true, useWorker: canUseWorker, disableForReducedMotion: true });
        live = { cannon, canvas, flights: 0 };
    }

    const flight = live;
    const shapes = [confetti.shapeFromPath({ path: 'M5 0 L10 9 L0 9 Z' }), confetti.shapeFromPath({ path: 'M12 0 L24 6 L24 18 L12 24 L0 18 L0 6 Z' }), 'circle' as const, 'square' as const];
    flight.flights++;

    void Promise.all(mergeConfettiShots(origin, window.innerHeight).map((shot) => flight.cannon({ ...shot, colors: COLORS, shapes }))).finally(() => {
        flight.flights--;

        if (flight.flights === 0 && live === flight) {
            live = null;
            flight.canvas.remove();
        }
    });
}
