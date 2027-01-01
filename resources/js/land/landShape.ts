import land from './land.json' with { type: 'json' };

/** The land in numbers. All distances are in land units from the summit, where the yak stands; up is positive. */

export type TimeOfDay = keyof typeof land.palettes;

/** How far each setup step has raised its mountain, from 0 to 1. */
export type Raise = readonly number[];

/** Where the summit lies in a pane, in pixels from its top-left corner, and how many pixels one unit is. */
export type LandPlace = { summitX: number; summitY: number; scale: number };

const HOUR_MS = 3_600_000;
const TIMES = Object.keys(land.hours) as TimeOfDay[];

export function timeOfDay(date: Date): TimeOfDay {
    return TIMES.filter((time) => date.getHours() >= land.hours[time]).at(-1) ?? 'night';
}

/** Until the light changes, by the clock on the wall. */
export function msUntilNextTime(date: Date): number {
    const next = TIMES.map((time) => land.hours[time]).find((hour) => hour > date.getHours()) ?? 24 + land.hours.morning;

    return next * HOUR_MS - (((date.getHours() * 60 + date.getMinutes()) * 60 + date.getSeconds()) * 1000 + date.getMilliseconds());
}

/** The height of a ridge line from 0 to 1. The line wraps round. */
export function heightAt(heights: readonly number[], x: number): number {
    const place = (((x / land.step) % heights.length) + heights.length) % heights.length;
    const index = Math.floor(place);
    const between = place - index;

    return (heights[index] * (1 - between) + heights[(index + 1) % heights.length] * between) / 999;
}

/** A hill of height 1 around `center`. */
function hill(x: number, center: number, width: number): number {
    return Math.exp(-((x - center) ** 2) / width ** 2);
}

/** Where the mountain of each step stands. Four steps are the usual setup, so they stand as in a real range. */
export function raiseCenters(count: number): number[] {
    if (count === 4) {
        return [-330, -110, 130, 345];
    }

    return Array.from({ length: count }, (_, index) => (count === 1 ? 130 : Math.round(-330 + (675 * index) / (count - 1))));
}

/** How high the land rises at `x`: two peaks beside the summit, or one mountain for each step that is done. */
function rise(ridge: number, x: number, raise: Raise | null): number {
    if (raise !== null) {
        const width = Math.min(110, Math.max(60, 440 / raise.length));
        const centers = raiseCenters(raise.length);

        return ridge > 1 ? 0.34 : 0.14 + raise.reduce((total, share, index) => total + 0.92 * share * hill(x, centers[index], width), 0);
    }
    if (ridge === 0) {
        return 0.6 + 1.12 * hill(x, 118, 105) + 0.34 * hill(x, -330, 120);
    }

    return ridge === 1 ? 0.6 + 0.55 * hill(x, -215, 120) + 0.3 * hill(x, 330, 110) : 0.6;
}

/** The top of a ridge above its own base, `0` being the farthest ridge. `pan` is how far the land has passed by. */
export function ridgeTop(ridge: number, x: number, pan: number, raise: Raise | null): number {
    const { heights, height, pace } = land.ridges[ridge];

    return heightAt(heights, x - pan * pace + ridge * 97) ** 1.35 * height * rise(ridge, x, raise);
}

/** The top of the front ridge. Smooth and highest at the summit, so the yak stands level. */
export function frontTop(x: number): number {
    return -(58 * (1 - hill(x, 0, 210)) + (heightAt(land.front, x + 300) - 0.5) * 26 * (1 - hill(x, 0, 34)));
}

/** The summit on a start screen: right of the middle, where the example requests leave the yak free, and low enough for the composer. */
export function startPlace(width: number, height: number): LandPlace {
    return width >= 700
        ? { summitX: Math.round(0.71 * width), summitY: height - 96, scale: Math.min(1, height / 660) }
        : { summitX: Math.round(0.88 * width), summitY: height - 60, scale: Math.min(0.66, height / 1000) };
}

/** The summit behind a wait: in the middle at the bottom, with room for the mountain of each step. */
export function waitPlace(width: number, height: number): LandPlace {
    return { summitX: Math.round(width / 2) - 5, summitY: height - 53, scale: Math.max(0, Math.min(0.55, width / 720, (height - 53) / 300)) };
}

/** The summit behind Ask Yak: in the middle, just above the strip of the page (`--ask-strip` in ask.css). */
export function askPlace(width: number, height: number): LandPlace {
    return { summitX: Math.round(width / 2), summitY: height - 92, scale: 0.46 };
}

/** The summit behind a project: in the middle of its box, sized so that the mountains fit in a low one. */
export function projectPlace(width: number, height: number): LandPlace {
    const scale = Math.min(0.5, height / 340);

    return { summitX: Math.round(width / 2), summitY: Math.round(height - 70 * scale), scale };
}
