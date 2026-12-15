import { Button } from '@geocodio/console-ui';
import { router, usePage } from '@inertiajs/react';
import { Check, CircleAlert, Loader2, RefreshCw } from 'lucide-react';
import { useEffect, useState } from 'react';
import { isStillWorking } from '@/components/async/asyncState';
import { useEmbed } from '@/embed/useEmbed';
import { csrfToken } from '@/lib/csrfToken';
import { discard, retry } from '@/routes/threads/messages';
import type { ActionRun } from '@/types/async';
import { isStepListShown, SEND_STEPS, stepStates } from './sendSteps';

async function post(url: string): Promise<{ text?: string } | null> {
    const response = await fetch(url, { method: 'POST', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });

    return response.ok ? ((await response.json().catch(() => ({}))) as { text?: string }) : null;
}

/**
 * What is happening to the message just sent, while Yak wakes the sandbox and prepares GitHub access in a job:
 * the step it is on, then either the turn takes over (the page drops the run) or the message is marked not sent
 * with Retry and Edit. Renders nothing while the page has no send run for this thread.
 */
export function SendProgress({ threadId, onEdit }: { threadId: string; onEdit?: (text: string) => void }) {
    const run = usePage<{ sendRun?: ActionRun | null }>().props.sendRun ?? null;
    const [now, setNow] = useState(() => Date.now());
    const [isBusy, setIsBusy] = useState(false);
    // The app shell has no composer to hand the text back to, so it offers Retry only.
    const isEmbedded = useEmbed() !== null;
    const isPending = run?.status === 'pending';

    useEffect(() => {
        if (!isPending) {
            return undefined;
        }

        setNow(Date.now());
        const timer = setInterval(() => setNow(Date.now()), 200);

        return () => clearInterval(timer);
    }, [isPending, run?.id]);

    if (run === null) {
        return null;
    }

    const settle = async (url: string, afterwards?: (body: { text?: string }) => void) => {
        setIsBusy(true);
        const body = await post(url).catch(() => null);
        setIsBusy(false);

        if (body !== null) {
            afterwards?.(body);
            router.reload({ only: ['sendRun', 'messages', 'composer'] });
        }
    };

    if (run.status === 'failed') {
        return (
            <div data-testid="send-failure" role="alert" className="flex items-start gap-2 rounded-card border border-hair bg-fail-soft px-3 py-2.5 text-[12.5px]">
                <CircleAlert size={14} className="mt-0.5 shrink-0 text-fail" aria-hidden="true" />
                <div className="min-w-0 flex-1 space-y-0.5">
                    <div className="font-semibold text-fail">Not sent to Yak</div>
                    {run.message && <div>{run.message}</div>}
                    <div className="flex items-center gap-2 pt-2">
                        <Button variant="secondary" icon={<RefreshCw size={13} />} pending={isBusy} onClick={() => void settle(retry.url(threadId))}>
                            Retry
                        </Button>
                        {!isEmbedded && (
                            <Button variant="secondary" disabled={isBusy} onClick={() => void settle(discard.url(threadId), (body) => onEdit?.(body.text ?? ''))}>
                                Edit
                            </Button>
                        )}
                    </div>
                </div>
            </div>
        );
    }

    if (!isStepListShown(run.startedAt, now)) {
        return null;
    }

    const states = stepStates(run.message);

    return (
        <div data-testid="send-progress" role="status" className="flex flex-col gap-1.5 rounded-control bg-panel-2 px-3 py-2.5 text-[12px]">
            {SEND_STEPS.map((step, index) => (
                <div key={step} className={states[index] === 'upcoming' ? 'flex items-center gap-2 text-faint' : states[index] === 'done' ? 'flex items-center gap-2 text-muted' : 'flex items-center gap-2'}>
                    {states[index] === 'done' && <Check size={13} className="text-ok" aria-hidden="true" />}
                    {states[index] === 'current' && <Loader2 size={13} className="animate-spin motion-reduce:animate-none" aria-hidden="true" />}
                    {states[index] === 'upcoming' && <span className="size-[13px] shrink-0 rounded-pill border border-hair" aria-hidden="true" />}
                    <span>{step}</span>
                    {states[index] === 'current' && isStillWorking(run, now) && <span className="text-faint">Still working</span>}
                </div>
            ))}
        </div>
    );
}
