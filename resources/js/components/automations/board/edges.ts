/** Geometry of the lines between the boxes of the board. Pure, so it is tested without a browser. */

export type Rect = { x: number; y: number; width: number; height: number };
export type Point = [number, number];

/** `flow` runs from the right side of a box to the left side of the next; `down` and `pair` run from bottom to top. */
export type EdgeShape = 'flow' | 'down' | 'pair';
export type EdgeStyle = 'live' | 'off';
export type EdgeSpec = { from: string; to: string; shape: EdgeShape; style: EdgeStyle; label?: string };
export type LaidEdge = Omit<EdgeSpec, 'label'> & { key: string; d: string; label: { text: string; x: number; y: number } | null; curve: Curve };

type Curve = { kind: 'cubic'; points: [Point, Point, Point, Point] } | { kind: 'line'; points: [Point, Point] };

/** The gap that an arrow head keeps from the box it points at. */
const HEAD_GAP = 2;
/** The two lines between prompt and memory sit this far left and right of the centre. */
const PAIR_OFFSET = 14;

const side = (rect: Rect, name: 'r' | 'l' | 'b' | 't'): Point => {
    switch (name) {
        case 'r':
            return [rect.x + rect.width, rect.y + rect.height / 2];
        case 'l':
            return [rect.x, rect.y + rect.height / 2];
        case 'b':
            return [rect.x + rect.width / 2, rect.y + rect.height];
        case 't':
            return [rect.x + rect.width / 2, rect.y];
    }
};

const fixed = (n: number): string => String(Math.round(n * 10) / 10);

/** The curve between two boxes, or null when one of them is not drawn. */
export function curveBetween(from: Rect, to: Rect, shape: EdgeShape): Curve {
    if (shape === 'flow') {
        const a = side(from, 'r');
        const b = side(to, 'l');
        const dx = (b[0] - a[0]) * 0.5;

        return { kind: 'cubic', points: [a, [a[0] + dx, a[1]], [b[0] - dx, b[1]], [b[0] - HEAD_GAP, b[1]]] };
    }

    const a = side(from, 'b');
    const b = side(to, 't');

    return shape === 'down'
        ? { kind: 'line', points: [a, [b[0], b[1] - HEAD_GAP]] }
        : { kind: 'line', points: [[a[0] - PAIR_OFFSET, a[1]], [b[0] - PAIR_OFFSET, b[1] - HEAD_GAP]] };
}

/** The point at `t` (0 to 1) along the curve; a replay moves its dot along these points. */
export function pointAt(curve: Curve, t: number): Point {
    const f = Math.min(1, Math.max(0, t));

    if (curve.kind === 'line') {
        const [a, b] = curve.points;

        return [a[0] + (b[0] - a[0]) * f, a[1] + (b[1] - a[1]) * f];
    }

    const [p0, p1, p2, p3] = curve.points;
    const u = 1 - f;
    const mix = (i: 0 | 1): number => u ** 3 * p0[i] + 3 * u * u * f * p1[i] + 3 * u * f * f * p2[i] + f ** 3 * p3[i];

    return [mix(0), mix(1)];
}

function pathOf(curve: Curve, shape: EdgeShape): string {
    if (curve.kind === 'cubic') {
        const [p0, p1, p2, p3] = curve.points;

        return `M${fixed(p0[0])} ${fixed(p0[1])} C${fixed(p1[0])} ${fixed(p1[1])} ${fixed(p2[0])} ${fixed(p2[1])} ${fixed(p3[0])} ${fixed(p3[1])}`;
    }

    const [a, b] = curve.points;

    if (shape !== 'pair') {
        return `M${fixed(a[0])} ${fixed(a[1])} L${fixed(b[0])} ${fixed(b[1])}`;
    }

    // Both lines of a pair run up, so the start head of the first points down into memory and the end head of the
    // second points up into the prompt: the prompt writes to memory and reads from it.
    const right = a[0] + PAIR_OFFSET * 2;

    return `M${fixed(b[0])} ${fixed(b[1])} L${fixed(a[0])} ${fixed(a[1])} M${fixed(right)} ${fixed(b[1])} L${fixed(right)} ${fixed(a[1] + HEAD_GAP)}`;
}

/** Where the number of an edge sits: on the middle of a flow, beside a vertical line. */
function labelPlace(curve: Curve, shape: EdgeShape): Point {
    const [x, y] = pointAt(curve, shape === 'flow' ? 0.5 : 0.25);

    return shape === 'down' ? [x + 44, y] : shape === 'pair' ? [x + 56, y] : [x, y];
}

/** Lays out every edge whose two boxes are on the board. */
export function layoutEdges(rects: Record<string, Rect | undefined>, specs: EdgeSpec[]): LaidEdge[] {
    return specs.flatMap((spec) => {
        const from = rects[spec.from];
        const to = rects[spec.to];

        if (from === undefined || to === undefined) {
            return [];
        }

        const curve = curveBetween(from, to, spec.shape);
        const place = spec.label === undefined || spec.label === '' ? null : labelPlace(curve, spec.shape);

        return [{ ...spec, key: `${spec.from}>${spec.to}`, d: pathOf(curve, spec.shape), curve, label: place === null ? null : { text: spec.label as string, x: place[0], y: place[1] } }];
    });
}

/** The board is a picture of three columns only while it is wide enough for them. */
export const STACKED_BELOW_PX = 560;
