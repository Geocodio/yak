import { cn } from '@geocodio/console-ui';
import { Check, CircleDashed, LoaderCircle } from 'lucide-react';
import { useState } from 'react';
import type { Step } from '@/types/redesign';
import { splitFixedStep, stepsWords, visibleSteps } from './boardWords';

const RADIUS = 5.5;
const CIRCUMFERENCE = 2 * Math.PI * RADIUS;

/** How much of the list is done, as a small ring next to the words. */
export function StepsRing({ steps, size = 14 }: { steps: Step[]; size?: number }) {
    const share = steps.length === 0 ? 0 : steps.filter((step) => step.state === 'done').length / steps.length;

    return (
        <svg width={size} height={size} viewBox="0 0 14 14" aria-hidden className="shrink-0 text-info">
            <circle cx="7" cy="7" r={RADIUS} fill="none" stroke="currentColor" strokeOpacity="0.25" strokeWidth="2" />
            {share > 0 && <circle cx="7" cy="7" r={RADIUS} fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeDasharray={CIRCUMFERENCE} strokeDashoffset={CIRCUMFERENCE * (1 - share)} transform="rotate(-90 7 7)" className="transition-[stroke-dashoffset] duration-200 ease-out motion-reduce:transition-none" />}
        </svg>
    );
}

export const STATE_WORD = { done: 'Done', active: 'Now', pending: 'Next' } as const;

/** The to-do list of a thread. `isLive` turns the active step's icon; a list nobody works on stands still. */
export function StepList({ steps, isLive }: { steps: Step[]; isLive: boolean }) {
    const [isWhole, setIsWhole] = useState(false);
    const { steps: shown, hidden } = isWhole ? { steps, hidden: 0 } : visibleSteps(steps);

    return (
        <div data-testid="step-list">
            <ol className="m-0 mt-1 grid list-none gap-1 p-0">
                {shown.map((step, index) => (
                    <li key={`${index}:${step.title}`} className={cn('grid grid-cols-[16px_minmax(0,1fr)] items-start gap-2 text-[13px]', step.state === 'active' ? 'text-body' : 'text-muted')} data-state={step.state} aria-current={step.state === 'active' ? 'step' : undefined}>
                        <span className="grid h-5 place-items-center" aria-hidden>
                            {step.state === 'done' ? <Check size={14} className="text-ok" /> : step.state === 'active' && isLive ? <LoaderCircle size={14} className="activity-spin text-info" /> : <CircleDashed size={14} />}
                        </span>
                        <span className="leading-5 wrap-break-word">
                            <span className="sr-only">{STATE_WORD[step.state]}: </span>
                            {splitFixedStep(step.title).title}
                        </span>
                    </li>
                ))}
            </ol>
            {hidden > 0 && (
                <button type="button" onClick={() => setIsWhole(true)} className="mt-1 cursor-pointer text-[12.5px] text-accent-text hover:underline" data-testid="step-list-all">
                    Show all {steps.length} steps
                </button>
            )}
        </div>
    );
}

/** The thread's own list while it works: what is done, what runs and what is left. */
export function StepsCard({ steps }: { steps: Step[] }) {
    return (
        <section className="ml-9 rounded-card border border-hair-strong bg-panel px-3.5 py-2.5 shadow-card" aria-label="Plan" data-testid="steps-card">
            <h4 className="flex items-center gap-2 text-[13px] font-medium text-body">
                <StepsRing steps={steps} />
                {stepsWords(steps)}
            </h4>
            <StepList steps={steps} isLive />
        </section>
    );
}
