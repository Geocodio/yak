import { cn } from '@geocodio/console-ui';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { isCalm, whileThinking } from '@/ask/motion';
import { YakMark } from '@/components/brand/YakMark';
import { useLookRevision } from '@/look/lookStore';
import { blendPalettes, drawLand, PALETTES, type Palette, type Rgb } from './drawLand';
import type { LandPlace, Raise } from './landShape';
import { useTimeOfDay } from './useTimeOfDay';

/** How far the land passes by in one second while Yak works, in land units. */
const PACE = 26;
/** How long one light takes to become the next. */
const LIGHT_SECONDS = 2;
/** How long the land takes to fade; `.land.is-leaving` in land.css has the same times. */
const LEAVE_MS = 600;
const LEAVE_CALM_MS = 150;

/** The text color of an element, whatever color space its theme writes it in. */
function textColor(element: Element): Rgb {
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = 1;
    const context = canvas.getContext('2d')!;
    context.fillStyle = getComputedStyle(element).color;
    context.fillRect(0, 0, 1, 1);
    const [red, green, blue] = context.getImageData(0, 0, 1, 1).data;

    return [red, green, blue];
}

type Scene = { pan: number; energy: number; raise: { at: number; speed: number }[]; from: Palette; to: Palette; share: number };

type Props = {
    place: (width: number, height: number) => LandPlace;
    /** The land passes by, because Yak works. Otherwise it stands still and costs nothing. */
    isPassing?: boolean;
    /** One mountain for each step, raised as the step finishes. */
    raise?: Raise;
    /** Draws in the text color of the element, in place of the light of the day. */
    isTinted?: boolean;
    hasYak?: boolean;
    isLeaving?: boolean;
    onGone?: () => void;
    className?: string;
    testId?: string;
};

/** The mountains that Yak stands in, over the whole of its positioned parent, in the light of the time of day. */
export function Land({ place, isPassing = false, raise, isTinted = false, hasYak = false, isLeaving = false, onGone, className, testId }: Props) {
    const rootRef = useRef<HTMLDivElement>(null);
    const canvasRef = useRef<HTMLCanvasElement>(null);
    const [size, setSize] = useState<{ width: number; height: number } | null>(null);
    const time = useTimeOfDay();
    const look = useLookRevision();
    const sceneRef = useRef<Scene>({ pan: 0, energy: 0, raise: (raise ?? []).map(() => ({ at: 0, speed: 0 })), from: PALETTES[time], to: PALETTES[time], share: 1 });
    const tintRef = useRef<Rgb | null>(null);
    const spot = size === null ? null : place(size.width, size.height);

    const paint = () => {
        const canvas = canvasRef.current;
        const context = canvas?.getContext('2d');
        if (!canvas || !context || size === null || spot === null) {
            return;
        }
        const scene = sceneRef.current;
        // A window can move to a screen of another density, so every drawing measures the canvas.
        const density = Math.min(2, window.devicePixelRatio || 1);
        const [pixelWidth, pixelHeight] = [Math.round(size.width * density), Math.round(size.height * density)];
        if (canvas.width !== pixelWidth || canvas.height !== pixelHeight) {
            canvas.width = pixelWidth;
            canvas.height = pixelHeight;
        }
        context.setTransform(density, 0, 0, density, 0, 0);
        drawLand(context, { ...size, place: spot, palette: blendPalettes(scene.from, scene.to, scene.share), pan: scene.pan, raise: raise === undefined ? null : scene.raise.map(({ at }) => at), tint: tintRef.current });
        if (raise !== undefined) {
            rootRef.current?.setAttribute('data-raised', String(scene.raise.filter(({ at }) => at > 0.99).length));
        }
    };

    /** Moves everything on by `seconds` and tells whether anything still moves. */
    const step = (seconds: number): boolean => {
        const scene = sceneRef.current;
        scene.energy += ((isPassing ? 1 : 0) - scene.energy) * Math.min(1, seconds * 4.5);
        scene.pan -= seconds * PACE * scene.energy;
        scene.share = Math.min(1, scene.share + seconds / LIGHT_SECONDS);
        scene.raise.forEach((mountain, index) => {
            mountain.speed += (120 * ((raise?.[index] ?? 0) - mountain.at) - 13 * mountain.speed) * seconds;
            mountain.at += mountain.speed * seconds;
        });

        return isPassing || scene.energy > 0.004 || scene.share < 1 || scene.raise.some(({ at, speed }, index) => Math.abs((raise?.[index] ?? 0) - at) > 0.002 || Math.abs(speed) > 0.002);
    };

    // The loop outlives a render, so it always reads the newest step and paint.
    const latest = useRef({ step, paint });
    latest.current = { step, paint };
    const [run] = useState(() => {
        const loop = whileThinking((seconds, energy) => {
            if (!latest.current.step(seconds)) {
                loop(false);
            }
            latest.current.paint();
            if (energy === 0) {
                rootRef.current?.setAttribute('data-moving', 'false');
            }
        });

        return loop;
    });

    useLayoutEffect(() => {
        const root = rootRef.current!;
        const measure = () => setSize((current) => (current?.width === root.clientWidth && current.height === root.clientHeight ? current : { width: root.clientWidth, height: root.clientHeight }));
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(root);

        return () => observer.disconnect();
    }, []);

    const width = size?.width ?? 0;
    const height = size?.height ?? 0;
    useLayoutEffect(() => {
        tintRef.current = isTinted ? textColor(rootRef.current!) : null;
        latest.current.paint();
    }, [width, height, isTinted, look, place]);

    const raised = raise?.join();
    useEffect(() => {
        const scene = sceneRef.current;
        if (scene.to !== PALETTES[time]) {
            scene.from = blendPalettes(scene.from, scene.to, scene.share);
            scene.to = PALETTES[time];
            scene.share = 0;
        }
        const targets = raised === undefined || raised === '' ? [] : raised.split(',').map(Number);
        scene.raise = targets.map((_, index) => scene.raise[index] ?? { at: 0, speed: 0 });

        if (isCalm()) {
            scene.share = 1;
            scene.raise = targets.map((at) => ({ at, speed: 0 }));
            latest.current.paint();
        } else if (latest.current.step(0)) {
            rootRef.current?.setAttribute('data-moving', 'true');
            run(true);
        }
    }, [time, raised, isPassing, run]);

    useEffect(() => () => run(false), [run]);

    const goneRef = useRef(onGone);
    goneRef.current = onGone;
    useEffect(() => {
        if (!isLeaving) {
            return undefined;
        }
        const timer = window.setTimeout(() => goneRef.current?.(), isCalm() ? LEAVE_CALM_MS : LEAVE_MS);

        return () => window.clearTimeout(timer);
    }, [isLeaving]);

    const yak = spot === null ? 0 : 74 * (0.43 + 0.37 * spot.scale);

    return (
        <div
            ref={rootRef}
            className={cn('land', isLeaving && 'is-leaving', className)}
            aria-hidden="true"
            data-testid={testId}
            data-state={isLeaving ? 'leaving' : 'waiting'}
            data-time={time}
            data-summit-x={spot?.summitX}
            data-summit-y={spot?.summitY}
            data-scale={spot?.scale}
        >
            <canvas ref={canvasRef} />
            {hasYak && spot !== null && (
                <span className="land-yak" style={{ width: yak, left: spot.summitX - yak / 2, top: spot.summitY + 3 * spot.scale - yak }}>
                    <YakMark className="block size-full" />
                </span>
            )}
        </div>
    );
}
