import { Button, cn } from '@geocodio/console-ui';
import { Loader2 } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { readableName } from '@/components/threads/conversation/stackLine';
import { formatDay } from '@/lib/format';
import { close, rerun } from '@/routes/threads';
import { STATUS_SURFACE } from '@/threads/panels/review/ReviewStatusParts';
import { sendPress } from '@/threads/panels/review/useReviewActions';
import { namesOf } from '@/threads/reviewStatus';
import type { StackChild } from '@/types/stack';
import { splitStarts, type Press } from './failedStarts';

/**
 * The bar of a main thread whose sub-threads never got a sandbox: start them again, or close them. Null while there is
 * nothing to show, so the page draws no empty row for it.
 *
 * @param onChanged reads the sub-threads again
 */
export function useFailedStartBar(subThreads: StackChild[], onChanged: () => void): ReactNode {
    const [presses, setPresses] = useState<Record<string, Press>>({});
    const [refusals, setRefusals] = useState<Record<string, string>>({});
    const { failed, starting, isClosing } = splitStarts(subThreads, presses);
    const shown = failed.length > 0 ? failed : starting;

    if (shown.length === 0) {
        return null;
    }

    const isStarting = failed.length === 0;
    const one = shown.length === 1;
    const refusal = shown.map((child) => refusals[child.id]).find((reason) => reason !== undefined) ?? null;
    const names = namesOf(shown.map((child) => readableName(child.name)));

    const press = async (kind: Press['kind']) => {
        setRefusals({});
        setPresses((all) => ({ ...all, ...Object.fromEntries(failed.map((child) => [child.id, { kind, failedAt: child.startFailedAt }])) }));
        await Promise.all(failed.map(async (child) => {
            const reason = await sendPress({ url: (kind === 'start' ? rerun : close).url(child.id), data: {} });

            if (reason !== null) {
                setPresses(({ [child.id]: _, ...rest }) => rest);
                setRefusals((all) => ({ ...all, [child.id]: reason }));
            }
        }));
        onChanged();
    };

    return (
        <section className={cn('flex items-center gap-x-3 gap-y-2.5 rounded-card border border-hair-strong py-2.5 pr-2.5 pl-3 max-sm:flex-wrap', STATUS_SURFACE[isStarting ? 'work' : 'you'])} aria-label="Sub-threads that could not start" data-testid="failed-start-bar">
            {isStarting && <Loader2 size={15} aria-hidden className="shrink-0 animate-spin text-info motion-reduce:animate-none" />}
            <div className="min-w-0 flex-1 text-[13.5px] leading-5 text-body max-sm:basis-full">
                <p className="m-0 font-semibold" role="status" data-testid="failed-start-title">
                    {isStarting ? `Starting ${names}` : one ? `${names} could not start` : `${shown.length} sub-threads could not start`}
                </p>
                {refusal !== null ? <p role="alert" className="m-0 text-[12.5px] leading-[18px] text-fail">{refusal}</p> : !isStarting && <p className="m-0 text-[12.5px] leading-[18px] text-muted">{one ? `Sandbox problem since ${formatDay(shown[0].startFailedAt ?? '')}` : names}</p>}
            </div>
            {!isStarting && (
                <>
                    <Button variant="tertiary" pending={isClosing} onClick={() => void press('close')} className="shrink-0 max-sm:h-11 max-sm:flex-1" data-testid="failed-start-close">{one ? 'Close' : shown.length === 2 ? 'Close both' : 'Close all'}</Button>
                    <Button variant="secondary" disabled={isClosing} onClick={() => void press('start')} className="shrink-0 max-sm:h-11 max-sm:flex-1" data-testid="failed-start-retry">{one ? 'Try again' : shown.length === 2 ? 'Try both again' : 'Try all again'}</Button>
                </>
            )}
        </section>
    );
}
