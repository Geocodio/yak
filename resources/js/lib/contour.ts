/** The hand-wobbled contour rings of the black hole (blackHole.ts), as SVG path data. */

/** Points per ring; enough that the wobble reads as a smooth curve. */
const POINTS_PER_RING = 140;

/** One wobbling ring. `scaleX` and `scaleY` stretch it into an ellipse; `center` is the ring's centre in both axes. */
export function ringPath(radius: number, scaleX: number, scaleY: number, center: number, hills: number, rough: number): string {
    let path = '';

    for (let index = 0; index < POINTS_PER_RING; index++) {
        const angle = (index / POINTS_PER_RING) * Math.PI * 2;
        const wobble = 1 + rough * (0.07 * Math.sin(hills * angle + 1.3) + 0.045 * Math.sin((hills + 2) * angle + 0.4) + 0.03 * Math.sin(Math.max(2, hills - 1) * angle + radius * 0.006));
        const x = center + radius * scaleX * wobble * Math.cos(angle);
        const y = center + radius * scaleY * wobble * Math.sin(angle);
        path += `${index === 0 ? 'M' : 'L'}${x.toFixed(1)} ${y.toFixed(1)}`;
    }

    return `${path}Z`;
}

/** The horizontal and vertical stretch of the rings. */
export function stretchFactors(stretch: number = 1.3): { scaleX: number; scaleY: number } {
    return { scaleX: Math.sqrt(stretch) * 1.03, scaleY: 1.03 / Math.sqrt(stretch) };
}
