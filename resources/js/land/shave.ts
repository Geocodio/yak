/** Shaving the yak in numbers. All distances are in units of its drawing, from the point between its feet; down is positive. */

export type Point = { x: number; y: number };

/** Half the width of the blade. */
export const BLADE = 5.6;
/** With this much off, the last wisps fall by themselves, so nobody has to hunt for them. */
const ENOUGH = 0.9;
/** A pointer that trembles on one spot is no stroke. */
const MIN_STROKE = 0.25;
const MAX_TUFTS = 400;
const GRAVITY = 105;
/** The cut hair piles up in columns this wide. */
const COLUMN = 2.4;
const MAX_PILE = 9;

/** The hair as a grid of spots, which a stroke takes off one by one. */
export function fullCoat(): Point[] {
    const coat: Point[] = [];
    for (let y = -56.5; y < -30; y += 2.3) {
        for (let x = -18.4; x < 19; x += 2.3) {
            coat.push({ x, y });
        }
    }

    return coat;
}

export const isStroke = (from: Point, to: Point): boolean => Math.hypot(to.x - from.x, to.y - from.y) >= MIN_STROKE;

/** What one stroke of the blade takes off, and what stays. */
export function shaveAlong(coat: readonly Point[], from: Point, to: Point): { left: Point[]; off: Point[] } {
    const [dx, dy] = [to.x - from.x, to.y - from.y];
    const length = dx * dx + dy * dy;
    const [left, off]: [Point[], Point[]] = [[], []];
    for (const spot of coat) {
        const share = length === 0 ? 0 : Math.max(0, Math.min(1, ((spot.x - from.x) * dx + (spot.y - from.y) * dy) / length));
        (Math.hypot(spot.x - from.x - share * dx, spot.y - from.y - share * dy) < BLADE ? off : left).push(spot);
    }

    return { left, off };
}

export const isBaldEnough = (left: number, all: number): boolean => left / all < 1 - ENOUGH;

export type Tuft = { x: number; y: number; speedX: number; speedY: number; turn: number; spin: number; length: number; shade: number; phase: number; isLying: boolean };

/** The cut hair: what still falls, and the pile around the feet. */
export class Shavings {
    readonly tufts: Tuft[] = [];

    private readonly pile = new Map<number, number>();

    private readonly random: () => number;

    constructor(random: () => number = Math.random) {
        this.random = random;
    }

    get isFalling(): boolean {
        return this.tufts.some(({ isLying }) => !isLying);
    }

    drop({ x, y }: Point, speedX = 0, speedY = 0): void {
        if (this.tufts.length >= MAX_TUFTS) {
            return;
        }
        const { random } = this;
        this.tufts.push({ x, y, speedX: speedX + (random() - 0.5) * 26, speedY: speedY - random() * 22, turn: random() * 6, spin: (random() - 0.5) * 9, length: 2.8 + random() * 3.2, shade: Math.floor(random() * 3), phase: random() * 6, isLying: false });
    }

    /** Moves everything on by `seconds`. A tuft that lies down slides off a column that is too steep. */
    fall(seconds: number, now: number): void {
        for (const tuft of this.tufts) {
            if (tuft.isLying) {
                continue;
            }
            tuft.speedY += GRAVITY * seconds;
            tuft.speedX *= 1 - 1.5 * seconds;
            tuft.speedY *= 1 - 0.9 * seconds;
            tuft.x += (tuft.speedX + Math.sin(now * 6 + tuft.phase) * 5) * seconds;
            tuft.y += tuft.speedY * seconds;
            tuft.turn += tuft.spin * seconds;

            let column = Math.round(tuft.x / COLUMN);
            if (tuft.speedY <= 0 || tuft.y < -this.heightOf(column)) {
                continue;
            }
            for (const side of this.random() < 0.5 ? [1, -1] : [-1, 1]) {
                if (this.heightOf(column) - this.heightOf(column + side) > 1) {
                    column += side;
                    tuft.x += side * COLUMN;
                }
            }
            tuft.y = -this.heightOf(column);
            tuft.turn = (this.random() - 0.5) * 0.9;
            tuft.isLying = true;
            this.pile.set(column, Math.min(MAX_PILE, this.heightOf(column) + 0.34));
        }
    }

    private heightOf(column: number): number {
        return this.pile.get(column) ?? 0;
    }
}
