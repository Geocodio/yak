import confetti from 'canvas-confetti';

const COLORS = ['#4DA841', '#e990a4', '#488DD2', '#FF9763', '#f2d12e', '#ec483c'];
const SHOTS = [
    { particleCount: 110, angle: 160, spread: 70, startVelocity: 55, decay: 0.92, gravity: 1.2, ticks: 180, scalar: 1.3 },
    { particleCount: 50, angle: 115, spread: 100, startVelocity: 38, decay: 0.92, gravity: 1.2, ticks: 180, scalar: 1.3 },
];

/** Where the cannon stands, as a share of the window. */
export type ConfettiOrigin = { x: number; y: number };

export function originOf(element: Element | null): ConfettiOrigin | null {
    if (element === null) {
        return null;
    }

    const box = element.getBoundingClientRect();

    return { x: (box.left + box.width / 2) / window.innerWidth, y: (box.top + box.height / 2) / window.innerHeight };
}

/**
 * Two shots of Geocodio's shapes and colours from the Merge button, over a canvas that covers the page and leaves
 * with the last piece. Nothing is drawn, and no canvas is made, when the system asks for reduced motion.
 */
export function fireMergeConfetti(origin: ConfettiOrigin | null): void {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return;
    }

    const canvas = document.createElement('canvas');
    canvas.setAttribute('aria-hidden', 'true');
    canvas.dataset.testid = 'merge-confetti';
    canvas.style.cssText = 'position:fixed;inset:0;width:100%;height:100%;pointer-events:none;z-index:2147483000';
    document.body.append(canvas);

    const cannon = confetti.create(canvas, { resize: true, useWorker: false, disableForReducedMotion: true });
    const shapes = [confetti.shapeFromPath({ path: 'M5 0 L10 9 L0 9 Z' }), confetti.shapeFromPath({ path: 'M12 0 L24 6 L24 18 L12 24 L0 18 L0 6 Z' }), 'circle' as const, 'square' as const];
    const at = origin ?? { x: 0.93, y: 0.05 };

    void Promise.all(SHOTS.map((shot) => cannon({ ...shot, origin: at, colors: COLORS, shapes }))).finally(() => canvas.remove());
}
