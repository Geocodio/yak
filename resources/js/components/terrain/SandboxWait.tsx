import { cn } from '@geocodio/console-ui';
import { Check } from 'lucide-react';
import type { ReactNode } from 'react';
import { Clock, TerrainMark, type TerrainStep } from './TerrainWait';

/**
 * A panel that waits for the sandbox: one card in the middle of the pane. The title says what the panel waits for and the
 * steps say what happens now, so no line repeats another. The conversation beside it already draws the contour rings, so
 * the card has only the small mark. `isCompact` puts the card above other content.
 */
export function SandboxWait({ title, subtitle, steps = [], since = null, isCompact = false, testId, stepsTestId, children }: { title: string; subtitle: string; steps?: TerrainStep[]; since?: number | null; isCompact?: boolean; testId: string; stepsTestId?: string; children?: ReactNode }) {
    return (
        <div className={cn('flex', isCompact ? 'shrink-0 p-3' : 'min-h-0 flex-1 overflow-auto p-6')} data-testid={testId}>
            <div className="m-auto flex w-full max-w-md flex-col rounded-card border border-hair bg-panel p-5">
                <div className="flex items-start gap-3.5">
                    <span className="flex size-7 shrink-0 items-center justify-center">
                        <TerrainMark size={28} />
                    </span>
                    <div className="min-w-0">
                        <h2 className="text-[15px] leading-snug font-semibold text-body">{title}</h2>
                        <p className="mt-0.5 text-[13px] text-muted">{subtitle}</p>
                    </div>
                </div>
                <span className="sr-only" role="status">
                    {steps.find((step) => step.state === 'current')?.label ?? title}
                </span>
                {steps.length > 0 && (
                    <ol className="mt-4 flex flex-col gap-2.5 border-t border-hair pt-4 text-[13px]" data-testid={stepsTestId}>
                        {steps.map((step) => (
                            <li key={step.key} className="flex items-center gap-3.5" aria-current={step.state === 'current' ? 'step' : undefined}>
                                <span className="flex w-7 shrink-0 justify-center">
                                    {step.state === 'done' ? <Check size={14} className="text-ok" aria-hidden /> : <span className={cn('size-1.5 rounded-pill', step.state === 'current' ? 'animate-pulse bg-accent-text' : 'border border-faint')} aria-hidden />}
                                </span>
                                <span key={step.label} className={cn('min-w-0 flex-1', step.state === 'current' ? 'terrain-fade font-medium text-body' : 'text-muted')} data-testid={step.state === 'current' && stepsTestId !== undefined ? `${stepsTestId}-current` : undefined}>
                                    {step.label}
                                </span>
                                {step.state === 'current' && since !== null && (
                                    <span aria-hidden="true">
                                        <Clock since={since} className="text-[12.5px]" />
                                    </span>
                                )}
                            </li>
                        ))}
                    </ol>
                )}
                {children}
            </div>
        </div>
    );
}
