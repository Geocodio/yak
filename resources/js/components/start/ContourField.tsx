import { useEffect, useImperativeHandle, useLayoutEffect, useMemo, useRef, useState, type CSSProperties, type RefObject } from 'react';
import { CONTOUR, buildContour, fieldGeometry, sameGeometry, waveMask, type FieldGeometry } from '@/lib/contour';
import type { StartFieldHandle } from './StartFieldContext';

const prefersReducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/**
 * Contour rings behind the composer, centred on `anchorRef` and filling its
 * positioned parent. The rings are built once per field size, breathe and
 * drift in CSS, and ripple outward on `wave()`. Under reduced motion the
 * rings stay still.
 */
export function ContourField({ anchorRef, handleRef }: { anchorRef: RefObject<HTMLElement | null>; handleRef: RefObject<StartFieldHandle | null> }) {
    const fieldRef = useRef<HTMLDivElement>(null);
    const [geometry, setGeometry] = useState<FieldGeometry | null>(null);

    useLayoutEffect(() => {
        const container = fieldRef.current?.parentElement;
        if (!container) {
            return;
        }
        let timer: number | undefined;

        const measure = () => {
            const anchor = anchorRef.current;
            if (!anchor) {
                return;
            }
            const box = container.getBoundingClientRect();
            const anchorBox = anchor.getBoundingClientRect();
            const next = fieldGeometry(box.width, box.height, anchorBox.left + anchorBox.width / 2 - box.left, anchorBox.top + anchorBox.height / 2 - box.top);

            setGeometry((current) => (sameGeometry(current, next) ? current : next));
        };

        measure();
        const observer = new ResizeObserver(() => {
            window.clearTimeout(timer);
            timer = window.setTimeout(measure, 120);
        });
        observer.observe(container);
        if (anchorRef.current) {
            observer.observe(anchorRef.current);
        }
        void document.fonts?.ready.then(measure);

        return () => {
            window.clearTimeout(timer);
            observer.disconnect();
        };
    }, [anchorRef]);

    // The rings only depend on the field's radius, so a moved or resized composer reuses them.
    const radius = geometry?.radius ?? 0;
    const contour = useMemo(() => (radius > 0 ? buildContour(radius) : null), [radius]);
    const mask = useMemo(() => waveMask(), []);

    useEffect(() => {
        const field = fieldRef.current;
        const pause = () => field?.classList.toggle('is-paused', document.hidden);
        pause();
        document.addEventListener('visibilitychange', pause);

        return () => document.removeEventListener('visibilitychange', pause);
    }, []);

    useImperativeHandle(handleRef, () => {
        const wave = () => {
            const field = fieldRef.current;
            if (!field || prefersReducedMotion()) {
                return;
            }
            field.classList.remove('is-waving');
            void field.offsetWidth;
            field.classList.add('is-waving');
        };

        return {
            wave,
        };
    }, []);

    const halo = Math.min(radius, CONTOUR.clearing + 150);

    const style = {
        left: geometry?.originX,
        top: geometry?.originY,
        width: radius * 2 || undefined,
        height: radius * 2 || undefined,
        '--contour-radius': `${radius}px`,
        '--contour-period': `${CONTOUR.breatheSpeed}s`,
        '--contour-depth': (CONTOUR.breatheDepth / 100).toFixed(4),
        '--contour-phase': `${(-CONTOUR.phase * CONTOUR.breatheSpeed).toFixed(2)}s`,
        '--contour-drift': `${(21600 / Math.abs(CONTOUR.drift)).toFixed(0)}s`,
        '--contour-wave-time': `${CONTOUR.waveTime}s`,
        '--contour-wave-intensity': CONTOUR.waveIntensity,
    } as CSSProperties;

    const viewBox = `0 0 ${radius * 2} ${radius * 2}`;

    return (
        <div ref={fieldRef} className="contour-field" style={style} aria-hidden="true" data-testid="contour-field">
            {contour && (
                <>
                    <div className="contour-layer contour-drift" style={{ animationDirection: CONTOUR.drift < 0 ? 'reverse' : undefined }}>
                        <div className="contour-layer">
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
                        </div>
                        <svg className="contour-svg contour-wave" viewBox={viewBox} style={{ WebkitMaskImage: mask, maskImage: mask }}>
                            <path d={contour.all} strokeWidth={(CONTOUR.weight * 1.5).toFixed(2)} />
                        </svg>
                    </div>
                    <div className="contour-halo" style={{ left: radius - halo, top: radius - halo, width: halo * 2, height: halo * 2 }} />
                </>
            )}
        </div>
    );
}
