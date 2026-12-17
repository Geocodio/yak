import { ringPath, stretchFactors } from './contour.ts';

/**
 * The black hole a closed thread falls into: the start screen's contour rings,
 * spiralling into a dark core. It plays once: the page falls in the moment the
 * person confirms and the core collapses behind it (or gives the page back when
 * the close does not start). The close itself carries on in the background.
 * Only `transform` and `opacity` move, so the compositor can run every frame.
 * Everything here is pure (path data, keyframes and timing), so it can be
 * tested without a DOM; `threadBlackHole.ts` plays it.
 */
export const BLACK_HOLE = {
    rings: 11,
    /** The innermost ring's radius, as a share of the field's radius. */
    innerShare: 0.12,
    /** When the page starts to fall in, just after the rings begin to turn. */
    swallowDelay: 80,
    swallowTime: 1150,
    ringTime: 900,
    /** How many times each ring falls in: once, the black hole never loops. */
    ringRounds: 1,
    /** The gap between one ring starting to fall in and the next, outermost first. */
    ringStagger: 55,
    /** How far a ring turns while it falls in, in degrees. */
    ringTurn: 140,
    coreSize: 54,
    coreOpenTime: 320,
    collapseTime: 380,
    /** The page coming back out of the hole when the close fails. */
    restoreTime: 450,
    /** The closed thread's row in the sidebar fades, then folds away, and is gone as the core closes. */
    rowFadeTime: 320,
    rowFoldTime: 260,
    /** How long the folded row stays hidden after the next page is on screen, for the list to drop it. */
    rowHoldAfter: 3000,
} as const;

/** One ring; `extent` is half the side of the square around the field's centre that holds all of it. */
export type BlackHoleRing = { d: string; delay: number; opacity: number; width: number; extent: number };

/** How rough the rings wobble, and the furthest a wobble reaches beyond the ring's radius. */
const RING_ROUGH = 1.6;
const RING_REACH = 1 + RING_ROUGH * (0.07 + 0.045 + 0.03);

/**
 * The rings of a field `2 * radius` square, outermost first. Each is a wobbling
 * contour ring; the outer ones start falling in first and are fainter, so the
 * field reads as a funnel towards the core.
 */
export function blackHoleRings(radius: number): BlackHoleRing[] {
    const { scaleX, scaleY } = stretchFactors();
    const rings: BlackHoleRing[] = [];
    const count = BLACK_HOLE.rings;

    for (let index = 0; index < count; index++) {
        const share = 1 - ((1 - BLACK_HOLE.innerShare) * index) / (count - 1);
        const width = index % 4 === 0 ? 1.8 : 1;
        rings.push({
            d: ringPath(radius * share, scaleX, scaleY, radius, 3, RING_ROUGH),
            delay: index * BLACK_HOLE.ringStagger,
            opacity: Number((0.22 + 0.5 * (index / (count - 1))).toFixed(3)),
            width,
            extent: Math.ceil(radius * share * Math.max(scaleX, scaleY) * RING_REACH + width + 2),
        });
    }

    return rings;
}

/** The radius a field needs to cover a box of this size from its centre, with a margin. */
export function blackHoleRadius(width: number, height: number): number {
    return Math.ceil(Math.hypot(width, height) / 2 + 40);
}

/**
 * The page falling in: it turns ever faster, shrinks to a point and fades. No blur: a filter over the whole page is
 * repainted every frame, while transform and opacity stay on the GPU.
 */
export function swallowKeyframes(): Keyframe[] {
    return [
        { transform: 'scale(1) rotate(0deg)', opacity: 1, offset: 0 },
        { transform: 'scale(0.94) rotate(-4deg)', opacity: 1, offset: 0.25 },
        { transform: 'scale(0.45) rotate(-70deg)', opacity: 0.85, offset: 0.65 },
        { transform: 'scale(0) rotate(-220deg)', opacity: 0, offset: 1 },
    ];
}

/** One ring falling in: it fades in, turns and shrinks into the core. */
export function ringKeyframes(opacity: number): Keyframe[] {
    return [
        { transform: 'scale(1) rotate(0deg)', opacity: 0, offset: 0 },
        { transform: 'scale(0.8) rotate(-30deg)', opacity, offset: 0.25 },
        { transform: `scale(0) rotate(-${BLACK_HOLE.ringTurn}deg)`, opacity: 0, offset: 1 },
    ];
}

/** The core opening as the rings start to turn. */
export function coreOpenKeyframes(): Keyframe[] {
    return [{ transform: 'scale(0)' }, { transform: 'scale(1)' }];
}

/** The core swallowing the last of the page: it swells once and closes. */
export function coreCollapseKeyframes(): Keyframe[] {
    return [
        { transform: 'scale(1)', offset: 0 },
        { transform: 'scale(1.25)', offset: 0.4 },
        { transform: 'scale(0)', offset: 1 },
    ];
}

/** How long the page takes to fall in, from the confirm, in milliseconds. */
export function swallowDuration(): number {
    return BLACK_HOLE.swallowDelay + BLACK_HOLE.swallowTime;
}

/** How long the whole black hole plays, from the confirm to the core closing. */
export function blackHoleDuration(): number {
    return swallowDuration() + BLACK_HOLE.collapseTime;
}

/** When the sidebar row starts to leave, so that it has folded away as the page has fallen in. */
export function rowLeaveDelay(): number {
    return Math.max(0, swallowDuration() - BLACK_HOLE.rowFadeTime - BLACK_HOLE.rowFoldTime);
}

/** The sidebar row leaving: it fades and slides towards the page first, then folds its height to nothing. */
export function rowKeyframes(height: number): Keyframe[] {
    const total = BLACK_HOLE.rowFadeTime + BLACK_HOLE.rowFoldTime;
    const faded = Number((BLACK_HOLE.rowFadeTime / total).toFixed(3));

    return [
        { opacity: 1, transform: 'translateX(0)', height: `${height}px`, offset: 0 },
        { opacity: 0, transform: 'translateX(8px)', height: `${height}px`, offset: faded },
        { opacity: 0, transform: 'translateX(8px)', height: '0px', offset: 1 },
    ];
}
