import { createContext, useContext, useEffect, useLayoutEffect, useMemo, useRef, useState, type CSSProperties } from 'react';
import { createPortal } from 'react-dom';
import { CONTOUR, buildContour, fieldGeometry, sameGeometry, waveMask, type FieldGeometry } from '@/lib/contour';

/** How long the field takes to fold into the band's mark once the wait is over; matches `.terrain-field.is-leaving`. */
export const FIELD_LEAVE_MS = 1100;

/**
 * The layer a waiting band may spread its terrain over: a box behind the content that covers the whole pane, as the
 * conversation gives one. Without it a band draws its rings inside its own box.
 */
const TerrainFieldHostContext = createContext<HTMLElement | null>(null);

export const TerrainFieldHost = TerrainFieldHostContext.Provider;

export function useTerrainFieldHost(): HTMLElement | null {
    return useContext(TerrainFieldHostContext);
}

const prefersReducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/**
 * The start screen's contour rings, spread over the whole `host` and centred on a point of `anchor` (`anchorX`,
 * `anchorY` from its top-left corner). Every change of `waves` sends a ripple across the field. `isLeaving` folds the
 * field into the anchor with a slow, slight twist and fades it out; `onGone` follows once it has.
 */
export function TerrainField({ host, anchor, anchorX, anchorY, waves, isLeaving, onGone }: { host: HTMLElement; anchor: HTMLElement; anchorX: number; anchorY: number; waves: number; isLeaving: boolean; onGone: () => void }) {
    const fieldRef = useRef<HTMLDivElement>(null);
    const [geometry, setGeometry] = useState<FieldGeometry | null>(null);
    const isFrozen = useRef(false);
    isFrozen.current = isLeaving;

    useLayoutEffect(() => {
        let timer: number | undefined;

        const measure = () => {
            // While it folds away the field stays where the wait was, even as the band shrinks to its one line.
            if (isFrozen.current) {
                return;
            }
            const box = host.getBoundingClientRect();
            const anchorBox = anchor.getBoundingClientRect();
            const next = fieldGeometry(box.width, box.height, anchorBox.left + anchorX - box.left, anchorBox.top + anchorY - box.top);

            setGeometry((current) => (sameGeometry(current, next) ? current : next));
        };

        measure();
        const observer = new ResizeObserver(() => {
            window.clearTimeout(timer);
            timer = window.setTimeout(measure, 80);
        });
        // The anchor moves when anything above it grows, so every box between it and the pane is watched.
        for (let element: HTMLElement | null = anchor; element !== null && element !== host.parentElement; element = element.parentElement) {
            observer.observe(element);
        }
        observer.observe(host);

        return () => {
            window.clearTimeout(timer);
            observer.disconnect();
        };
    }, [host, anchor, anchorX, anchorY]);

    useEffect(() => {
        const field = fieldRef.current;
        const pause = () => field?.classList.toggle('is-paused', document.hidden);
        pause();
        document.addEventListener('visibilitychange', pause);

        return () => document.removeEventListener('visibilitychange', pause);
    }, [geometry !== null]);

    const firstWaves = useRef(waves);
    useEffect(() => {
        const field = fieldRef.current;
        if (!field || waves === firstWaves.current || prefersReducedMotion()) {
            return;
        }
        field.classList.remove('is-waving');
        void field.offsetWidth;
        field.classList.add('is-waving');
    }, [waves]);

    const goneRef = useRef(onGone);
    goneRef.current = onGone;
    useEffect(() => {
        if (!isLeaving) {
            return;
        }
        const timer = window.setTimeout(() => goneRef.current(), FIELD_LEAVE_MS + 50);

        return () => window.clearTimeout(timer);
    }, [isLeaving]);

    const radius = geometry?.radius ?? 0;
    const contour = useMemo(() => (radius > 0 ? buildContour(radius) : null), [radius]);
    const mask = useMemo(() => waveMask(), []);

    if (geometry === null || contour === null) {
        return null;
    }

    const style = {
        left: geometry.originX,
        top: geometry.originY,
        width: radius * 2,
        height: radius * 2,
        '--contour-radius': `${radius}px`,
        '--contour-period': `${CONTOUR.breatheSpeed}s`,
        '--contour-depth': (CONTOUR.breatheDepth / 100).toFixed(4),
        '--contour-phase': `${(-CONTOUR.phase * CONTOUR.breatheSpeed).toFixed(2)}s`,
        '--contour-drift': `${(21600 / Math.abs(CONTOUR.drift)).toFixed(0)}s`,
        '--contour-wave-time': `${CONTOUR.waveTime}s`,
        '--contour-wave-intensity': CONTOUR.waveIntensity,
    } as CSSProperties;
    const viewBox = `0 0 ${radius * 2} ${radius * 2}`;

    return createPortal(
        <div ref={fieldRef} className={`contour-field terrain-field${isLeaving ? ' is-leaving' : ''}`} style={style} data-testid="terrain-field" data-state={isLeaving ? 'leaving' : 'waiting'}>
            <div className="contour-layer contour-drift">
                <svg className="contour-svg contour-even" viewBox={viewBox}>
                    {contour.even.map((ring, index) => (
                        <path key={index} d={ring.d} strokeOpacity={ring.opacity} strokeWidth={ring.width} />
                    ))}
                </svg>
                <svg className="contour-svg contour-odd" viewBox={viewBox}>
                    {contour.odd.map((ring, index) => (
                        <path key={index} d={ring.d} strokeOpacity={ring.opacity} strokeWidth={ring.width} />
                    ))}
                </svg>
                <svg className="contour-svg contour-wave" viewBox={viewBox} style={{ WebkitMaskImage: mask, maskImage: mask }}>
                    <path d={contour.all} strokeWidth={(CONTOUR.weight * 1.5).toFixed(2)} />
                </svg>
            </div>
        </div>,
        host,
    );
}
