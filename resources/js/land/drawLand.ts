import land from './land.json' with { type: 'json' };
import { frontTop, ridgeTop, type LandPlace, type Raise, type TimeOfDay } from './landShape.ts';

export type Rgb = readonly [number, number, number];

/** The colors of the land in one light. `mist` lies in the valleys. */
export type Palette = { mist: Rgb; ridges: readonly Rgb[]; front: Rgb };

export type LandFrame = { width: number; height: number; place: LandPlace; palette: Palette; pan: number; raise: Raise | null; /** One color for the whole land, in place of the light of the day. */ tint: Rgb | null };

/** How strong each ridge shows over the page, from far to near, and the front. */
const STRENGTHS = [0.34, 0.39, 0.44, 0.49];
const FRONT_STRENGTH = 0.38;
/** A tinted land is a quiet backdrop. */
const TINT_STRENGTH = 0.55;
const BLACK: Rgb = [0, 0, 0];

function rgb(hex: string): Rgb {
    const value = parseInt(hex.slice(1), 16);

    return [value >> 16, (value >> 8) & 255, value & 255];
}

const mix = (from: Rgb, to: Rgb, share: number): Rgb => [from[0] + (to[0] - from[0]) * share, from[1] + (to[1] - from[1]) * share, from[2] + (to[2] - from[2]) * share];
const css = (color: Rgb, alpha: number) => `rgba(${color.map(Math.round).join(',')},${Number(alpha.toFixed(3))})`;

export const PALETTES = Object.fromEntries(Object.entries(land.palettes).map(([time, { sky, ridges, front }]) => [time, { mist: rgb(sky[2]), ridges: ridges.map(rgb), front: rgb(front) }])) as unknown as Record<TimeOfDay, Palette>;

export function blendPalettes(from: Palette, to: Palette, share: number): Palette {
    return { mist: mix(from.mist, to.mist, share), ridges: from.ridges.map((ridge, index) => mix(ridge, to.ridges[index], share)), front: mix(from.front, to.front, share) };
}

/**
 * Draws the ridges and the front over whatever is behind the canvas. Each one first cuts its own shape out of those
 * behind it, so the land is see-through as a whole and no ridge shines through another.
 */
export function drawLand(context: CanvasRenderingContext2D, { width, height, place, palette, pan, raise, tint }: LandFrame): void {
    const { summitX, summitY, scale } = place;

    const layer = (top: (x: number) => number, gradientEnd: number, stops: [number, string][]) => {
        let highest = height;
        context.beginPath();
        context.moveTo(-4, height);
        for (let x = -4; x <= width + 4; x += 1.5) {
            const y = summitY - top((x - summitX) / scale) * scale;
            highest = Math.min(highest, y);
            context.lineTo(x, y);
        }
        context.lineTo(width + 4, height);
        context.globalCompositeOperation = 'destination-out';
        context.fillStyle = '#000';
        context.fill();
        context.globalCompositeOperation = 'source-over';
        const gradient = context.createLinearGradient(0, highest, 0, Math.max(gradientEnd, highest + 1));
        for (const [offset, color] of stops) {
            gradient.addColorStop(offset, color);
        }
        context.fillStyle = gradient;
        context.fill();
    };

    context.clearRect(0, 0, width, height);
    // A hidden pane measures 0, and a pane lower than the land has no room for it.
    if (width <= 0 || height <= 0 || scale <= 0) {
        return;
    }
    land.ridges.forEach(({ base }, ridge) => {
        const color = tint ?? palette.ridges[ridge];
        const strength = STRENGTHS[ridge] * (tint === null ? 1 : TINT_STRENGTH);
        const haze = 0.62 - 0.1 * ridge;

        layer(
            (x) => ridgeTop(ridge, x, pan, raise) - base,
            summitY + (base + 14) * scale,
            [
                [0, css(color, strength)],
                [1, tint === null ? css(mix(color, palette.mist, haze), strength) : css(color, strength * (1 - haze))],
            ],
        );
    });
    const front = tint ?? palette.front;
    const strength = FRONT_STRENGTH * (tint === null ? 1 : TINT_STRENGTH);
    layer(frontTop, Math.max(height, summitY + 70), [
        [0, css(tint ?? mix(front, palette.ridges[3], 0.35), strength)],
        [0.5, css(front, strength)],
        [1, css(tint ?? mix(front, BLACK, 0.14), strength)],
    ]);
}
