import { Loader2 } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import type { ActionRun } from '@/types/async';
import { isStillWorking } from './asyncState';

type Props = {
    run: Pick<ActionRun, 'status' | 'startedAt' | 'message'>;
    /** What the job is doing, in plain words, e.g. "Pushing the branch and opening the pull request on GitHub". */
    status: string;
    /** Optional step labels; the run's message, when it names one of them, marks the current step. */
    steps?: string[];
    children?: ReactNode;
};

/**
 * The status line under a pending action's button: what the job is doing, which step it is on, and
 * "Still working" once it has taken over 20 seconds. The caller renders the button itself in its
 * disabled, progress-label form.
 */
export function PendingAction({ run, status, steps, children }: Props) {
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        if (run.status !== 'pending') {
            return undefined;
        }

        setNow(Date.now());
        const timer = setInterval(() => setNow(Date.now()), 1000);

        return () => clearInterval(timer);
    }, [run.status, run.startedAt]);

    if (run.status !== 'pending') {
        return null;
    }

    const current = steps?.findIndex((step) => step === run.message) ?? -1;

    return (
        <div data-testid="pending-action" role="status" className="space-y-1.5 text-[12.5px] text-muted">
            <div className="flex items-center gap-2">
                <Loader2 size={13} className="shrink-0 animate-spin text-faint motion-reduce:animate-none" aria-hidden="true" />
                <span>{current >= 0 && steps ? steps[current] : status}</span>
                {isStillWorking(run, now) && <span className="text-faint">Still working</span>}
            </div>
            {steps && steps.length > 0 && (
                <ol className="flex flex-wrap gap-x-3 gap-y-1 pl-5 text-[12px]">
                    {steps.map((step, index) => (
                        <li key={step} className={index < current ? 'text-ok' : index === current ? 'font-medium text-text' : 'text-faint'}>
                            {step}
                        </li>
                    ))}
                </ol>
            )}
            {children}
        </div>
    );
}
