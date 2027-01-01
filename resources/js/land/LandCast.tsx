import confetti from 'canvas-confetti';
import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState, type RefObject } from 'react';
import { isCalm } from '@/ask/motion';
import { YakMark } from '@/components/brand/YakMark';
import { MARK_VIEW_BOX } from '@/components/brand/markArtwork';
import { browserStorage } from '@/lib/openInMacApp';
import { cn } from '@geocodio/console-ui';
import { SHAVED, secretsAt } from './landSecrets';
import { ridgeTop, type LandPlace, type TimeOfDay } from './landShape';
import land from './land.json' with { type: 'json' };

const SHAVED_ON = 'yak:shaved-on';
const HAIR = ['#ecdfc1', '#f6eed9'];
const FIREWORKS = ['#e3976b', '#7f9a5e', '#8ba7be', '#f0c75e', '#c98bb9'];
const SNOW = ['#b3c6d6', '#d3dfe9'];
/** A page that stays open stands still again after this. */
const SNOW_MS = 20_000;
const YETI_PX = 34;
/** The yeti walks on the second ridge from the front, there and back, and then it is gone. */
const YETI_RIDGE = 2;
const YETI_WALK_MS = 30_000;
const YETI_STEPS = 90;
/** The land fades in first, then the yeti comes up behind its ridge, and then it walks. */
const YETI_WAIT_MS = 1700;

const today = () => new Date().toDateString();

/**
 * Calls `onHit` for a click on the element, which has `data-near` while the pointer is on it. The land takes no clicks itself: the page scrolls over it. So a click counts
 * when it lands on the empty page around the content, never on something that stands over the land.
 */
function useClickThrough(ref: RefObject<Element | null>, onHit: () => void): void {
    const latest = useRef(onHit);
    latest.current = onHit;

    useEffect(() => {
        const pageOf = () => ref.current?.closest<HTMLElement>('.land')?.parentElement;
        const isOn = ({ target, clientX, clientY }: MouseEvent): boolean => {
            const box = ref.current?.getBoundingClientRect();
            if (box === undefined || !(target instanceof Element) || pageOf()?.contains(target) !== true || target.closest('[data-over-land] > *') !== null) {
                return false;
            }

            return clientX >= box.left && clientX <= box.right && clientY >= box.top && clientY <= box.bottom;
        };
        const onClick = (event: MouseEvent) => isOn(event) && latest.current();
        let isNear = false;
        const setNear = (next: boolean) => {
            const page = pageOf();
            if (next !== isNear && page != null) {
                isNear = next;
                ref.current?.toggleAttribute('data-near', next);
                page.style.cursor = next ? 'pointer' : '';
            }
        };
        const onMove = (event: PointerEvent) => setNear(event.pointerType !== 'touch' && isOn(event));
        document.addEventListener('click', onClick);
        document.addEventListener('pointermove', onMove, { passive: true });

        return () => {
            setNear(false);
            document.removeEventListener('click', onClick);
            document.removeEventListener('pointermove', onMove);
        };
    }, [ref]);
}

/** Throws particles over the land, on a canvas that exists only once something flies. */
function useParticles(ref: RefObject<Element | null>): (options: confetti.Options) => void {
    const sky = useRef<{ canvas: HTMLCanvasElement; fire: confetti.CreateTypes } | null>(null);

    useEffect(() => () => {
        sky.current?.fire.reset();
        sky.current?.canvas.remove();
        sky.current = null;
    }, []);

    return useCallback((options) => {
        const root = ref.current?.closest('.land');
        if (isCalm() || root == null) {
            return;
        }
        if (sky.current === null) {
            const canvas = document.createElement('canvas');
            canvas.dataset.testid = 'land-particles';
            root.append(canvas);
            sky.current = { canvas, fire: confetti.create(canvas, { resize: true }) };
        }
        void sky.current.fire({ shapes: ['circle'], flat: true, ...options });
    }, [ref]);
}

function Yeti({ place, width, hasPumpkin }: { place: LandPlace; width: number; hasPumpkin: boolean }) {
    const ref = useRef<HTMLSpanElement>(null);
    const [state, setState] = useState<'walking' | 'waving' | 'hiding'>('walking');
    const walk = useRef<Animation | null>(null);
    const { summitX, summitY, scale } = place;

    useLayoutEffect(() => {
        const at = (share: number, facing: number, step = 0): string => {
            const x = width * (0.1 + 0.45 * share);
            const y = summitY - (ridgeTop(YETI_RIDGE, (x - summitX) / scale, 0, null) - land.ridges[YETI_RIDGE].base) * scale;

            return `translate(${x - YETI_PX / 2}px, ${y - YETI_PX + 3 - (step % 2) * 1.6}px) scaleX(${facing})`;
        };
        const yeti = ref.current!;
        if (isCalm()) {
            yeti.style.transform = at(0.5, 1);

            return undefined;
        }
        const steps = Array.from({ length: YETI_STEPS + 1 }, (_, step) => step);
        const animation = yeti.animate([...steps.map((step) => ({ transform: at(step / YETI_STEPS, 1, step) })), ...steps.map((step) => ({ transform: at(1 - step / YETI_STEPS, -1, step) }))], { delay: YETI_WAIT_MS, duration: YETI_WALK_MS, fill: 'both' });
        animation.onfinish = () => setState('hiding');
        walk.current = animation;

        return () => animation.cancel();
    }, [summitX, summitY, scale, width]);

    useClickThrough(ref, () => {
        if (state === 'walking') {
            walk.current?.pause();
            setState('waving');
        }
    });

    useEffect(() => {
        if (state !== 'waving') {
            return undefined;
        }
        const timer = window.setTimeout(() => setState('hiding'), 1100);

        return () => window.clearTimeout(timer);
    }, [state]);

    return (
        <span ref={ref} className="land-yeti" data-state={state} data-testid="land-yeti">
            <svg viewBox="0 0 34 34">
                <g fill="#e9eef3">
                    <rect x="8" y="5" width="18" height="24" rx="8" />
                    <rect className="land-yeti-leg" x="9" y="25" width="6" height="9" rx="3" />
                    <rect className="land-yeti-leg" x="19" y="25" width="6" height="9" rx="3" />
                    <rect x="4.5" y="14" width="5" height="13" rx="2.5" />
                    <rect className="land-yeti-arm" x="24" y="14" width="5" height="13" rx="2.5" />
                </g>
                {hasPumpkin ? (
                    <g>
                        <path d="M17 4V1.5" stroke="#6f8a50" strokeWidth="2" strokeLinecap="round" />
                        <ellipse cx="17" cy="11" rx="10" ry="8" fill="#d97a4e" />
                        <path d="M17 3.5v15M11.5 5q-2.5 6 0 12M22.5 5q2.5 6 0 12" stroke="#b25730" strokeWidth="0.9" fill="none" />
                        <path d="M12 10.5l2-3 2 3zM18 10.5l2-3 2 3zM11.5 13h11l-2 2.6-1.8-1.2-1.7 1.4-1.7-1.4-1.8 1.2z" fill="#3a1f12" />
                    </g>
                ) : (
                    <g>
                        <rect x="11" y="9" width="12" height="8" rx="4" fill="#7c93a8" />
                        <circle cx="15" cy="13" r="1.3" fill="#12161d" />
                        <circle cx="19.5" cy="13" r="1.3" fill="#12161d" />
                    </g>
                )}
            </svg>
        </span>
    );
}

/** The yak on the summit, and what hides around it: it can be shaved, some nights a yeti walks by, and it keeps a few dates. */
export function LandCast({ place, width, time, installedOn }: { place: LandPlace; width: number; time: TimeOfDay; installedOn: string | null }) {
    const yakRef = useRef<HTMLSpanElement>(null);
    const throwParticles = useParticles(yakRef);
    // The hair grows back overnight.
    const [cuts, setCuts] = useState(() => (browserStorage('localStorage')?.getItem(SHAVED_ON) === today() ? SHAVED : 0));
    const { hasFireworks, hasSnow, hasHat, yeti } = useMemo(() => secretsAt(new Date(), time, installedOn), [time, installedOn]);
    const size = 74 * (0.43 + 0.37 * place.scale);

    useClickThrough(yakRef, () => {
        if (!isCalm()) {
            yakRef.current!.animate([{ transform: 'none' }, { transform: 'translateX(-2px) rotate(-4deg)' }, { transform: 'translateX(2px) rotate(3deg)' }, { transform: 'rotate(-1deg)' }, { transform: 'none' }], { duration: 320, easing: 'ease-out' });
        }
        if (cuts === SHAVED) {
            return;
        }
        setCuts(cuts + 1);
        if (cuts + 1 === SHAVED) {
            try {
                browserStorage('localStorage')?.setItem(SHAVED_ON, today());
            } catch {
                // A full storage: the hair is back on the next visit.
            }
        }
        const [yak, sky] = [yakRef.current!.getBoundingClientRect(), yakRef.current!.closest('.land')!.getBoundingClientRect()];
        const isCoat = cuts + 1 === SHAVED;
        // A tuft falls where it hung: the five hang side by side over the face.
        const hungAt = isCoat ? 0.5 : 0.5 + (cuts - 2) * 0.1;
        throwParticles({ particleCount: isCoat ? 44 : 14, spread: isCoat ? 150 : 90, startVelocity: 9, gravity: 0.7, ticks: 55, scalar: 0.35, colors: HAIR, origin: { x: (yak.left + yak.width * hungAt - sky.left) / sky.width, y: (yak.top + yak.height * (isCoat ? 0.35 : 0.5) - sky.top) / sky.height } });
    });

    useEffect(() => {
        if (!hasFireworks) {
            return undefined;
        }
        let count = 0;
        const timer = window.setInterval(() => {
            const burst = { spread: 360, gravity: 0.4, origin: { x: 0.12 + Math.random() * 0.76, y: 0.1 + Math.random() * 0.35 } };
            throwParticles({ ...burst, particleCount: 46, startVelocity: 20, ticks: 90, scalar: 0.7, colors: [FIREWORKS[count % FIREWORKS.length]] });
            throwParticles({ ...burst, particleCount: 16, startVelocity: 9, ticks: 65, scalar: 0.45, colors: [FIREWORKS[(count + 3) % FIREWORKS.length]] });
            if (++count === 9) {
                window.clearInterval(timer);
            }
        }, 520);

        return () => window.clearInterval(timer);
    }, [hasFireworks, throwParticles]);

    useEffect(() => {
        if (!hasSnow) {
            return undefined;
        }
        const timer = window.setInterval(() => throwParticles({ particleCount: 1, startVelocity: 0, ticks: 600, gravity: 0.35, drift: Math.random() - 0.5, scalar: 0.5 + Math.random() * 0.5, colors: [SNOW[Math.floor(Math.random() * SNOW.length)]], origin: { x: Math.random(), y: -0.02 } }), 90);
        const end = window.setTimeout(() => window.clearInterval(timer), SNOW_MS);

        return () => {
            window.clearInterval(timer);
            window.clearTimeout(end);
        };
    }, [hasSnow, throwParticles]);

    return (
        <>
            {yeti !== null && <Yeti place={place} width={width} hasPumpkin={yeti === 'pumpkin'} />}
            <span ref={yakRef} className={cn('land-yak', cuts === SHAVED && 'is-shaved')} data-cuts={cuts} style={{ width: size, left: place.summitX - size / 2, top: place.summitY + 3 * place.scale - size }}>
                <YakMark className="block size-full" />
                {cuts === SHAVED && (
                    <svg viewBox={MARK_VIEW_BOX} className="land-yak-face" data-testid="land-yak-shaved">
                        <g className="land-yak-eyes">
                            <g fill="#fff"><circle cx="-6.5" cy="-36" r="4.2" /><circle cx="6.5" cy="-36" r="4.2" /></g>
                            <g fill="#2b2a26"><circle cx="-6" cy="-35.4" r="2" /><circle cx="7" cy="-35.4" r="2" /></g>
                        </g>
                        <path d="M-10 -43q3.5 -2.6 6.6 -.8M10 -43q-3.5 -2.6 -6.6 -.8" stroke="#48627a" strokeWidth="1.5" fill="none" strokeLinecap="round" />
                        <path d="M-9 -51q4 -3 9 -2.6" stroke="#c4d6e4" strokeWidth="1.7" fill="none" strokeLinecap="round" />
                    </svg>
                )}
                {hasHat && (
                    <svg viewBox="0 0 30 30" className="land-yak-hat" data-testid="land-yak-hat">
                        <path d="M15 2 25 27H5z" fill="#b45c35" />
                        <path d="M10.5 14l11 5M8 21l8 4" stroke="#f6eed9" strokeWidth="2" />
                        <circle cx="15" cy="3" r="3" fill="#f6eed9" />
                    </svg>
                )}
            </span>
        </>
    );
}
