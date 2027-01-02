import { cn } from '@geocodio/console-ui';
import { Check } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useNow } from '@/components/activity/Elapsed';
import { RidgeMark } from '@/components/brand/RidgeMark';
import { setupSeconds } from '@/components/threads/conversation/threadStart';
import { TerrainField, useTerrainFieldHost } from './TerrainField';

export type TerrainStep = { key: string; label: string; state: 'done' | 'current' | 'upcoming' | 'failed'; seconds?: number | null };

export function Clock({ since, className }: { since: number; className?: string }) {
    const now = useNow(100);

    return <span className={cn('tnum shrink-0 text-[14px] text-faint', className)}>{setupSeconds(Math.max(0, now - since))}</span>;
}

/**
 * A wait on the sandbox: the step that runs now, the finished ones under it, and the mountains behind the whole pane
 * (`TerrainFieldHost`), where every finished step raises one more. `ready` folds the band into its one line, and the
 * land fades. A band that is ready when it first shows draws no land.
 */
export function TerrainWait({ steps, current, since = null, ready = null, testId = 'terrain-wait' }: { steps: TerrainStep[]; current: string | null; since?: number | null; ready?: ReactNode; testId?: string }) {
    const done = steps.filter((step) => step.state === 'done');
    const isReady = ready !== null;
    const fieldHost = useTerrainFieldHost();
    const [hasField, setHasField] = useState(!isReady);
    if (!isReady && !hasField) {
        setHasField(true);
    }

    return (
        <div className={cn('terrain-band', isReady && 'is-settled')} data-testid={testId} data-state={isReady ? 'ready' : 'waiting'}>
            {fieldHost !== null && hasField && <TerrainField host={fieldHost} raise={steps.map(({ state }) => (state === 'done' ? 1 : 0))} isLeaving={isReady} onGone={() => setHasField(false)} />}
            {isReady ? (
                <div className="terrain-fade flex h-9 items-center gap-2.5">
                    <RidgeMark size={28} isStill />
                    {ready}
                </div>
            ) : (
                <div className="terrain-labels start-glow" role="status">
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
