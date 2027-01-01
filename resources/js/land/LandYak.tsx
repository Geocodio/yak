import { useEffect, useId, useLayoutEffect, useRef, useState, type PointerEvent as ReactPointerEvent, type RefObject } from 'react';
import { isCalm } from '@/ask/motion';
import { YakMark } from '@/components/brand/YakMark';
import { MARK_VIEW_BOX } from '@/components/brand/markArtwork';
import { browserStorage } from '@/lib/openInMacApp';
import { cn } from '@geocodio/console-ui';
import { frontTop, type LandPlace } from './landShape';
import { BLADE, fullCoat, isBaldEnough, isStroke, shaveAlong, Shavings, type Point } from './shave';
import { useClickThrough } from './useClickThrough';

const SHAVED_ON = 'yak:shaved-on';
const HAIR = ['#ecdfc1', '#f6eed9', '#e0d0a8'];
/** The width of the drawing in its own units, and how far its feet are from its top. */
const MARK = 74;
const FEET = 73.5;
/** How wide the yak is while somebody shaves it: wide enough to aim a razor and to see its face. */
const CLOSE_PX = 172;
/** How long the yak stays close after the last stroke, to shake itself off and blush. */
const ADMIRE_MS = 2800;
const ADMIRE_CALM_MS = 900;
/** A little longer than the transition of its size in land.css. */
const WALK_SECONDS = 0.6;
const SHAKE_AFTER = 0.4;
const SHAKE_SECONDS = 0.9;

const today = () => new Date().toDateString();
const within = (limit: number, value: number) => Math.max(-limit, Math.min(limit, value));

/** Pulls a value back to 0, past it and back again. */
class Spring {
    at = 0;

    private speed = 0;

    constructor(private readonly pull: number, private readonly drag: number) {}

    push(speed: number): void {
        this.speed += speed;
    }

    step(seconds: number): number {
        this.speed += (-this.at * this.pull - this.speed * this.drag) * seconds;
        this.at += this.speed * seconds;

        return this.at;
    }

    get isStill(): boolean {
        return Math.abs(this.at) < 0.01 && Math.abs(this.speed) < 0.1;
    }
}

/**
 * The yak on the summit. A press brings it close; then a razor in place of the pointer takes its hair off where somebody holds and drags it. It goes back to the summit when
 * it is bald, on Escape and on a press beside it, half shaved if need be. The strokes change the drawing directly: a render for each move of the pointer would be too slow.
 */
export function LandYak({ ref: yakRef, place, hasHat }: { ref: RefObject<HTMLSpanElement | null>; place: LandPlace; hasHat: boolean }) {
    const maskId = useId();
    const poseRef = useRef<HTMLSpanElement>(null);
    const cutRef = useRef<SVGPathElement>(null);
    const hairRef = useRef<SVGGElement>(null);
    const squintRef = useRef<SVGGElement>(null);
    const pupilsRef = useRef<SVGGElement>(null);
    const razorRef = useRef<SVGSVGElement>(null);
    const canvasRef = useRef<HTMLCanvasElement>(null);
    const [isClose, setIsClose] = useState(false);
    // The hair grows back overnight.
    const [isBald, setIsBald] = useState(() => browserStorage('localStorage')?.getItem(SHAVED_ON) === today());
    const size = 74 * (0.43 + 0.37 * place.scale);

    const [scene] = useState(() => ({
        coat: fullCoat(),
        cuts: '',
        shavings: new Shavings(),
        lean: new Spring(260, 15),
        squash: new Spring(320, 16),
        sway: new Spring(190, 9),
        blade: { x: 0, y: 0 } as Point,
        /** The end of the stroke so far, while the razor is held down. */
        stroke: null as Point | null,
        tilt: 0,
        squint: 0,
        shakeAt: -Infinity,
        /** Until when the yak comes closer or goes back; the pile of hair goes with it. */
        walksUntil: 0,
        frame: null as number | null,
        last: 0,
    }));

    /** Where a point of the window is on the drawing. */
    const onDrawing = ({ clientX, clientY }: { clientX: number; clientY: number }): Point => {
        const box = yakRef.current!.getBoundingClientRect();

        return { x: ((clientX - box.left) / box.width - 0.5) * MARK, y: ((clientY - box.top) / box.height) * MARK - FEET };
    };

    const drawShavings = (unit: number) => {
        const canvas = canvasRef.current!;
        const context = canvas.getContext('2d')!;
        const density = Math.min(2, window.devicePixelRatio || 1);
        const [pixelWidth, pixelHeight] = [Math.round(canvas.clientWidth * density), Math.round(canvas.clientHeight * density)];
        if (canvas.width !== pixelWidth || canvas.height !== pixelHeight) {
            canvas.width = pixelWidth;
            canvas.height = pixelHeight;
        }
        context.setTransform(1, 0, 0, 1, 0, 0);
        context.clearRect(0, 0, canvas.width, canvas.height);
        context.lineCap = 'round';
        context.lineWidth = 1.9;
        for (const { x, y, turn, length, shade } of scene.shavings.tufts) {
            // The pile follows the ground, which the yak is closer to or farther from.
            const ground = -frontTop((x * unit) / place.scale) * place.scale;
            context.setTransform(density * unit, 0, 0, density * unit, density * (place.summitX + x * unit), density * (place.summitY + 2 * place.scale + ground + y * unit));
            context.rotate(turn);
            context.strokeStyle = HAIR[shade];
            context.beginPath();
            context.moveTo(-length / 2, 0);
            context.quadraticCurveTo(0, -length * 0.55, length / 2, 0);
            context.stroke();
        }
    };

    /** Draws the next moment and tells whether anything still moves. */
    const step = (seconds: number, now: number): boolean => {
        const { lean, squash, sway, shavings, blade } = scene;
        const shaking = now - scene.shakeAt;
        const isShaking = shaking < SHAKE_SECONDS;
        const shake = shaking > 0 && isShaking ? Math.sin(shaking * 46) * 9 * (1 - shaking / SHAKE_SECONDS) : 0;
        if (shake !== 0 && shavings.tufts.length > 0 && Math.random() < 0.3) {
            shavings.drop({ x: (Math.random() - 0.5) * 34, y: -45 - Math.random() * 8 }, shake * 6, -20);
        }
        const tall = squash.step(seconds);
        poseRef.current!.style.transform = `rotate(${(within(7, lean.step(seconds)) + shake).toFixed(2)}deg) scale(${(1 + tall * 0.5).toFixed(3)}, ${(1 - tall).toFixed(3)})`;
        hairRef.current!.setAttribute('transform', `translate(0 -56) skewX(${within(9, -sway.step(seconds)).toFixed(2)}) translate(0 56)`);
        shavings.fall(seconds, now);

        const isAtEyes = scene.stroke !== null && Math.hypot(blade.x, blade.y + 37) < 17;
        scene.squint += ((isAtEyes ? 1 : 0) - scene.squint) * Math.min(1, seconds * 14);
        squintRef.current!.setAttribute('transform', `translate(0 -36) scale(1 ${(1 - 0.68 * scene.squint).toFixed(2)}) translate(0 36)`);
        scene.tilt *= 1 - Math.min(1, seconds * 9);
        razorRef.current!.style.setProperty('--tilt', `${scene.tilt.toFixed(1)}deg`);

        drawShavings(yakRef.current!.getBoundingClientRect().width / MARK);

        return now < scene.walksUntil || isShaking || scene.stroke !== null || shavings.isFalling || scene.squint > 0.01 || Math.abs(scene.tilt) > 0.1 || ![lean, squash, sway].every(({ isStill }) => isStill);
    };

    const latest = useRef({ step, drawShavings });
    latest.current = { step, drawShavings };

    /** Moves until everything lies still again. With reduced motion only the cut itself shows. */
    const [run] = useState(() => () => {
        if (scene.frame !== null || isCalm()) {
            return;
        }
        const tick = (now: number) => {
            const seconds = Math.min(1 / 30, (now - scene.last) / 1000);
            scene.last = now;
            scene.frame = latest.current.step(seconds, now / 1000) ? requestAnimationFrame(tick) : null;
        };
        scene.last = performance.now();
        scene.frame = requestAnimationFrame(tick);
    });

    useEffect(() => () => {
        cancelAnimationFrame(scene.frame ?? 0);
        scene.frame = null;
    }, [scene]);

    useEffect(() => {
        // A yak that nobody touched yet stands still, so the page draws nothing.
        if (!isClose && scene.walksUntil === 0) {
            return;
        }
        scene.walksUntil = performance.now() / 1000 + WALK_SECONDS;
        run();
    }, [isClose, run, scene]);

    useLayoutEffect(() => {
        if (scene.shavings.tufts.length > 0) {
            latest.current.drawShavings(yakRef.current!.getBoundingClientRect().width / MARK);
        }
    }, [place.summitX, place.summitY, place.scale, scene, yakRef]);

    const shakeOff = (after: number) => {
        scene.shakeAt = performance.now() / 1000 + after;
        run();
    };

    const finish = () => {
        setIsBald(true);
        scene.stroke = null;
        try {
            browserStorage('localStorage')?.setItem(SHAVED_ON, today());
        } catch {
            // A full storage: the hair is back on the next visit.
        }
        if (!isCalm()) {
            scene.coat.forEach((spot) => scene.shavings.drop(spot, 0, -10));
            shakeOff(SHAKE_AFTER);
        }
    };

    const strokeTo = (to: Point) => {
        const from = scene.stroke;
        if (from === null || !isStroke(from, to)) {
            return;
        }
        const { left, off } = shaveAlong(scene.coat, from, to);
        scene.stroke = to;
        scene.cuts += `M${from.x.toFixed(1)} ${from.y.toFixed(1)}L${to.x.toFixed(1)} ${to.y.toFixed(1)}`;
        cutRef.current!.setAttribute('d', scene.cuts);
        if (off.length === 0) {
            return;
        }
        scene.coat = left;
        const all = fullCoat().length;
        yakRef.current!.dataset.shaved = String(Math.round((1 - left.length / all) * 100));
        if (!isCalm()) {
            const [dx, dy] = [to.x - from.x, to.y - from.y];
            off.forEach((spot) => scene.shavings.drop(spot, dx * 9, dy * 4));
            scene.lean.push(within(2.4, dx) * 9);
            scene.squash.push(within(2, dy) * 0.16);
            scene.sway.push(dx * 14);
        }
        if (isBaldEnough(left.length, all)) {
            finish();
        }
    };

    const moveRazor = (event: { clientX: number; clientY: number }) => {
        const razor = razorRef.current!;
        const pane = razor.closest('.land')!.getBoundingClientRect();
        razor.style.translate = `${event.clientX - pane.left}px ${event.clientY - pane.top}px`;
        const next = onDrawing(event);
        if (!isCalm()) {
            scene.tilt = within(32, scene.tilt + (next.x - scene.blade.x) * 3);
        }
        scene.blade = next;
        // The eyes follow the blade.
        pupilsRef.current!.setAttribute('transform', `translate(${within(1.9, next.x / 9).toFixed(2)} ${within(1.7, (next.y + 36) / 9).toFixed(2)})`);
    };

    const hold = (event: { pointerId: number; clientX: number; clientY: number }) => {
        yakRef.current!.setPointerCapture(event.pointerId);
        yakRef.current!.toggleAttribute('data-held', true);
        moveRazor(event);
        scene.stroke = scene.blade;
        run();
    };

    const letGo = () => {
        scene.stroke = null;
        yakRef.current!.removeAttribute('data-held');
    };

    useClickThrough(yakRef, {
        cursor: isBald ? 'pointer' : 'none',
        onHit: (event) => {
            if (isClose) {
                return;
            }
            if (isBald) {
                shakeOff(0);

                return;
            }
            setIsClose(true);
            if (event.type === 'pointerdown') {
                hold(event);
            }
        },
        onNear: (event) => {
            if (!isBald && !isClose) {
                moveRazor(event);
                run();
            }
        },
    });

    const onPointerMove = (event: ReactPointerEvent) => {
        if (isBald) {
            return;
        }
        // One event can stand for several moves, and a fast stroke must not skip a spot.
        const moves = scene.stroke === null ? [] : (event.nativeEvent.getCoalescedEvents?.() ?? []);
        moveRazor(event);
        run();
        if (scene.stroke === null) {
            return;
        }
        // While the yak still comes closer, the razor only waits for it.
        if (yakRef.current!.getBoundingClientRect().width < closeSize * 0.9) {
            scene.stroke = scene.blade;

            return;
        }
        for (const move of moves) {
            strokeTo(onDrawing(move));
        }
        strokeTo(scene.blade);
    };

    useEffect(() => {
        if (!isClose) {
            return undefined;
        }
        const page = yakRef.current!.closest<HTMLElement>('.land')!.parentElement!;
        const onPress = ({ target }: PointerEvent) => target instanceof Node && !yakRef.current!.contains(target) && setIsClose(false);
        const onKey = ({ key }: KeyboardEvent) => key === 'Escape' && setIsClose(false);
        page.style.userSelect = 'none';
        document.addEventListener('pointerdown', onPress);
        document.addEventListener('keydown', onKey);

        return () => {
            page.style.userSelect = '';
            document.removeEventListener('pointerdown', onPress);
            document.removeEventListener('keydown', onKey);
        };
    }, [isClose, yakRef]);

    useEffect(() => {
        if (!isClose || !isBald) {
            return undefined;
        }
        const timer = window.setTimeout(() => setIsClose(false), isCalm() ? ADMIRE_CALM_MS : ADMIRE_MS);

        return () => window.clearTimeout(timer);
    }, [isClose, isBald]);

    const closeSize = Math.min(CLOSE_PX, Math.max(size, place.summitY));

    return (
        <>
            <span
                ref={yakRef}
                className={cn('land-yak', isClose && 'is-close', isBald && 'is-shaved')}
                style={{ width: size, left: place.summitX - size / 2, top: place.summitY + 3 * place.scale - size, scale: isClose ? closeSize / size : undefined }}
                onPointerDown={(event) => isClose && !isBald && event.button === 0 && hold(event)}
                onPointerMove={onPointerMove}
                onPointerUp={letGo}
                onPointerCancel={letGo}
            >
                <span ref={poseRef} className="land-yak-pose">
                    <YakMark className="land-yak-skin" />
                    <svg viewBox={MARK_VIEW_BOX} className="land-yak-face" data-testid="land-yak-face">
                        <path d="M-9 -51q4 -3 9 -2.6" stroke="#c4d6e4" strokeWidth="1.7" fill="none" strokeLinecap="round" />
                        <path className="land-yak-brows" d="M-10 -43q3.5 -2.6 6.6 -.8M10 -43q-3.5 -2.6 -6.6 -.8" stroke="#48627a" strokeWidth="1.5" fill="none" strokeLinecap="round" />
                        <g ref={squintRef}>
                            <g className="land-yak-eyes">
                                <g fill="#fff"><circle cx="-6.5" cy="-36" r="4.2" /><circle cx="6.5" cy="-36" r="4.2" /></g>
                                <g ref={pupilsRef} transform="translate(.5 .6)" fill="#2b2a26"><circle cx="-6.5" cy="-36" r="2" /><circle cx="6.5" cy="-36" r="2" /></g>
                            </g>
                        </g>
                        <g className="land-yak-cheeks" fill="#e3976b"><ellipse cx="-13" cy="-29.5" rx="2.6" ry="1.5" /><ellipse cx="13" cy="-29.5" rx="2.6" ry="1.5" /></g>
                    </svg>
                    <svg viewBox={MARK_VIEW_BOX} className="land-yak-hair" data-testid="land-yak-hair">
                        <mask id={maskId} maskUnits="userSpaceOnUse" x="-60" y="-90" width="120" height="120">
                            <rect x="-60" y="-90" width="120" height="120" fill="#fff" />
                            <path ref={cutRef} stroke="#000" strokeWidth={BLADE * 2} strokeLinecap="round" />
                        </mask>
                        <g mask={`url(#${maskId})`}>
                            <g ref={hairRef}><YakMark x="-37" y="-73.5" width="74" height="74" /></g>
                        </g>
                    </svg>
                    {hasHat && (
                        <svg viewBox="0 0 30 30" className="land-yak-hat" data-testid="land-yak-hat">
                            <path d="M15 2 25 27H5z" fill="#b45c35" />
                            <path d="M10.5 14l11 5M8 21l8 4" stroke="#f6eed9" strokeWidth="2" />
                            <circle cx="15" cy="3" r="3" fill="#f6eed9" />
                        </svg>
                    )}
                </span>
            </span>
            <canvas ref={canvasRef} className="land-shavings" />
            <svg ref={razorRef} viewBox="-15 -14.5 30 34" className="land-razor" data-testid="land-razor" style={{ width: 30 * (isClose ? closeSize / MARK : 0.95) }}>
                <path d="M0 16V-12" stroke="#2b2a26" strokeWidth="4" strokeLinecap="round" />
                <path d="M0 7V4" stroke="#b45c35" strokeWidth="4.2" />
                <path d="M-.9 14V-8" stroke="#6b6a66" strokeWidth=".9" strokeLinecap="round" />
                <rect x="-6.6" y="-17" width="13.2" height="5.6" rx="2" fill="#3a3934" />
                <path d="M-5 -17.2H5" stroke="#e0d6bf" strokeWidth="1.6" strokeLinecap="round" />
            </svg>
        </>
    );
}
