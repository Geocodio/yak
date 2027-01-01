import { cn } from '@geocodio/console-ui';
import { Check } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { useNow } from '@/components/activity/Elapsed';
import { setupSeconds } from '@/components/threads/conversation/threadStart';
import { TerrainField, useTerrainFieldHost } from './TerrainField';
import { stepRings, TERRAIN_CENTER, terrainRings } from './terrainRings';

export type TerrainStep = { key: string; label: string; state: 'done' | 'current' | 'upcoming' | 'failed'; seconds?: number | null };

const TERRAIN = terrainRings();

/** Where the band draws its centre: the svg sits 10px left of the band. */
const MARK_X = TERRAIN_CENTER - 10;

export function Clock({ since, className }: { since: number; className?: string }) {
    const now = useNow(100);

    return <span className={cn('tnum shrink-0 text-[14px] text-faint', className)}>{setupSeconds(Math.max(0, now - since))}</span>;
}

/**
 * A wait on the sandbox, drawn as terrain: contour rings breathe and drift while the steps run, and every finished step
 * raises one more ring at the centre and sends a ripple out. `ready` folds the band into its one line and shrinks the
 * rings into a small mark. The motion is CSS only, stops while the tab is hidden, and under reduced motion the rings
 * stand still and a new ring simply appears.
 *
 * Inside a `TerrainFieldHost` (the conversation) the terrain is not boxed in: the start screen's rings spread over the
 * whole pane from the band's centre, every finished step ripples across them, and once the wait is over they fold
 * into the small mark and fade. A band that is ready when it first shows draws no field.
 */
export function TerrainWait({ steps, current, since = null, ready = null, testId = 'terrain-wait', className }: { steps: TerrainStep[]; current: string | null; since?: number | null; ready?: ReactNode; testId?: string; className?: string }) {
    const bandRef = useRef<HTMLDivElement>(null);
    const done = steps.filter((step) => step.state === 'done');
    const raised = Math.min(steps.length, done.length + (ready === null ? 1 : 0));
    const rings = useMemo(() => stepRings(steps.length), [steps.length]);
    const isReady = ready !== null;
    const fieldHost = useTerrainFieldHost();
    const isFilled = fieldHost !== null;
    const [hasField, setHasField] = useState(!isReady);
    const [band, setBand] = useState<HTMLDivElement | null>(null);
    if (!isReady && !hasField) {
        setHasField(true);
    }

    useEffect(() => {
        const band = bandRef.current;
        const pause = () => band?.classList.toggle('is-paused', document.hidden);
        pause();
        document.addEventListener('visibilitychange', pause);

        return () => document.removeEventListener('visibilitychange', pause);
    }, []);

    return (
        <div
            ref={(element) => {
                bandRef.current = element;
                setBand(element);
            }}
            className={cn('terrain-band', isReady && 'is-settled', isFilled && 'is-filled', className)} data-testid={testId} data-state={isReady ? 'ready' : 'waiting'}>
            {fieldHost !== null && band !== null && hasField && <TerrainField host={fieldHost} anchor={band} anchorX={MARK_X} anchorY={TERRAIN_CENTER} waves={done.length} isLeaving={isReady} onGone={() => setHasField(false)} />}
            <svg className="terrain-svg" width={isFilled ? 140 : 1100} height="140" viewBox={isFilled ? '0 0 140 140' : '0 0 1100 140'} aria-hidden="true">
                <g className="terrain-settle">
                    <g className="terrain-breathe">
                        {!isFilled && (
                            <g className="terrain-drift">
                                {TERRAIN.map((ring, index) => (
                                    <path key={index} d={ring.d} strokeWidth={ring.width} strokeOpacity={ring.opacity} />
                                ))}
                            </g>
                        )}
                        {rings.slice(0, raised).map((d, index) => (
                            <g key={index}>
                                <path className="terrain-step" d={d} strokeWidth={1.8} />
                                <path className="terrain-wave" d={d} strokeWidth={1.4} />
                            </g>
                        ))}
                        {!isReady && <circle className="terrain-dot" cx={TERRAIN_CENTER} cy={TERRAIN_CENTER} r={4} />}
                    </g>
                </g>
            </svg>
            {isReady ? (
                <div className="terrain-ready">{ready}</div>
            ) : (
                <div className="terrain-labels" role="status">
                    <div className="flex min-w-0 flex-col gap-2">
                        {current !== null && (
                            <p key={current} className="terrain-fade text-[17px] leading-snug font-medium text-body" data-testid={`${testId}-current`}>
                                {current}
                            </p>
                        )}
                        {done.length > 0 && (
                            <ul className="flex flex-wrap gap-x-4 gap-y-1.5 text-[13px] text-muted">
                                {done.map((step) => (
                                    <li key={step.key} className="terrain-fade inline-flex items-center gap-1.5" data-testid={`${testId}-done`}>
                                        <Check size={14} className="shrink-0 text-ok" aria-hidden />
                                        {step.label}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                    {since !== null && <Clock since={since} />}
                </div>
            )}
        </div>
    );
}

/** The small breathing contour mark of the step that runs now, in place of a spinner. */
export function TerrainMark({ size = 16, className }: { size?: number; className?: string }) {
    return (
        <svg className={cn('terrain-mark', className)} width={size} height={size} viewBox="0 0 16 16" aria-hidden="true">
            <ellipse cx="8" cy="8" rx="2.2" ry="1.9" strokeWidth="1.3" />
            <ellipse cx="8" cy="8" rx="4.6" ry="3.8" strokeWidth="1.1" strokeOpacity="0.7" />
            <ellipse cx="8" cy="8" rx="7" ry="5.8" strokeWidth="1" strokeOpacity="0.4" />
        </svg>
    );
}
