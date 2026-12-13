import { Button, Dialog, Skeleton, cn } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { useCallback, useEffect, useState } from 'react';
import { formatAgo } from '@/lib/format';
import { runs as runsRoute } from '@/routes/automations';
import { show } from '@/routes/threads';
import type { AutomationRow, AutomationRunMark } from '@/types/automations';
import { RUN_KINDS } from './automationText';
import { KIND_CLASS } from './RunStrip';

type State = { status: 'loading' } | { status: 'error' } | { status: 'ready'; runs: AutomationRunMark[] };

/** The server sends at most this many runs. */
const MOST_RUNS = 100;

/** Every run of one automation, newest first. A run that made a thread links to it. */
export function RunHistoryDialog({ row, onClose }: { row: AutomationRow; onClose: () => void }) {
    const [state, setState] = useState<State>({ status: 'loading' });
    const [attempt, setAttempt] = useState(0);

    const load = useCallback((signal: AbortSignal) => {
        setState({ status: 'loading' });
        fetch(runsRoute.url(row.id), { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal })
            .then((response) => (response.ok ? (response.json() as Promise<{ runs: AutomationRunMark[] }>) : Promise.reject(new Error(String(response.status)))))
            .then((body) => setState({ status: 'ready', runs: body.runs }))
            .catch((error: unknown) => {
                if (!(error instanceof DOMException && error.name === 'AbortError')) {
                    setState({ status: 'error' });
                }
            });
    }, [row.id]);

    useEffect(() => {
        const controller = new AbortController();
        load(controller.signal);

        return () => controller.abort();
    }, [load, attempt]);

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && onClose()}
            title={`Runs of ${row.name}`}
            description={state.status === 'ready' && state.runs.length === MOST_RUNS ? `The newest ${MOST_RUNS} runs.` : undefined}
            width="w-[min(560px,100vw)]"
            footer={<Button variant="secondary" onClick={onClose}>Close</Button>}
        >
            <div className="min-h-40" data-testid="automation-runs" aria-live="polite">
                {state.status === 'loading' && (
                    <div className="grid gap-2" aria-label="Loading runs" role="status">
                        {[0, 1, 2, 3].map((index) => <Skeleton key={index} className="h-9 w-full" />)}
                    </div>
                )}
                {state.status === 'error' && (
                    <div className="grid justify-items-start gap-2 text-[13px]" role="alert">
                        <p className="text-muted">The runs did not load.</p>
                        <Button variant="secondary" onClick={() => setAttempt((count) => count + 1)}>Try again</Button>
                    </div>
                )}
                {state.status === 'ready' && state.runs.length === 0 && <p className="text-[13px] text-muted">It has not run yet.</p>}
                {state.status === 'ready' && state.runs.length > 0 && (
                    <ul className="m-0 grid max-h-[55dvh] list-none gap-px overflow-y-auto p-0">
                        {state.runs.map((run) => (
                            <li key={run.id} className="flex items-start gap-3 border-b border-hair py-2.5 text-[13px] last:border-b-0">
                                <i className={cn('mt-[3px] block h-3.5 w-2 shrink-0 rounded-[2px]', KIND_CLASS[RUN_KINDS[run.state].kind])} aria-hidden="true" />
                                <span className="min-w-0 flex-1">
                                    <span className={cn('block wrap-anywhere', run.headline === null ? 'text-muted' : 'font-medium text-body')}>{run.headline ?? RUN_KINDS[run.state].label}</span>
                                    <span className="block text-[12px] text-faint">{run.headline === null ? '' : `${RUN_KINDS[run.state].label}, `}{formatAgo(run.at)}</span>
                                </span>
                                {run.threadId !== null && (
                                    <Link href={show.url(run.threadId)} aria-label={`Open the thread of ${run.headline ?? RUN_KINDS[run.state].label}`} className="-my-1.5 inline-flex h-9 shrink-0 items-center rounded-control px-2 text-[12.5px] text-accent-text hover:underline">
                                        Open
                                    </Link>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </Dialog>
    );
}
