import { router } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { Check, CircleAlert, Clock, Loader2, RefreshCw } from 'lucide-react';
import { useLayoutEffect, useRef, useState } from 'react';
import { Card } from '@/components/accounts/AccountsSection';
import { PendingAction } from '@/components/async/PendingAction';
import { retry } from '@/routes/servers/copies';
import type { Server, TemplateCopy } from '@/types/servers';
import { reloadServers } from './reload';
import { copyWhen, failedNote, shortList } from './serverRules';
import { Fold } from '@/components/Fold';

const ICONS: Record<TemplateCopy['state'], { icon: typeof Check; className: string; label: string }> = {
    ready: { icon: Check, className: 'text-ok', label: 'Ready' },
    copying: { icon: Loader2, className: 'animate-spin text-info motion-reduce:animate-none', label: 'Copying' },
    pending: { icon: Clock, className: 'text-faint', label: 'Waiting' },
    deleting: { icon: Clock, className: 'text-faint', label: 'Deleting' },
    failed: { icon: CircleAlert, className: 'text-fail', label: 'Failed' },
};

function CopyRow({ copy, server, onTry }: { copy: TemplateCopy; server: Server; onTry: () => void }) {
    const [isSending, setIsSending] = useState(false);
    const [refusal, setRefusal] = useState<string | null>(null);
    const { icon: Icon, className, label } = ICONS[copy.state];
    // While the copy runs, the row says so; before that it waits for the job.
    const waitingRun = copy.state === 'copying' || copy.retry?.status !== 'pending' ? null : copy.retry;
    const isStarting = isSending || waitingRun !== null;
    const row = useRef<HTMLLIElement>(null);
    const holdsFocus = useRef(false);

    // The button goes away or is disabled, and the row moves as its state changes: both drop the focus.
    useLayoutEffect(() => {
        if (holdsFocus.current && document.activeElement === document.body) {
            row.current?.focus({ preventScroll: true });
        }
    });
    const note = copy.state === 'failed' ? failedNote(copy, server) : copy.note;
    const retryFailure = copy.state === 'failed' && copy.retry?.status === 'failed' && copy.retry.message !== copy.error ? copy.retry.message : null;

    const tryAgain = () => {
        holdsFocus.current = true;
        row.current?.focus({ preventScroll: true });
        onTry();
        setRefusal(null);
        setIsSending(true);
        router.post(retry.url({ server: server.name, copy: copy.id }), {}, {
            preserveScroll: true,
            onError: (errors) => setRefusal(errors.copy ?? null),
            // The copy is gone: the reload takes its row away.
            onHttpException: (response) => {
                if (response.status !== 404) {
                    return true;
                }
                reloadServers();

                return false;
            },
            onFinish: () => setIsSending(false),
        });
    };

    return (
        <li
            ref={row}
            tabIndex={-1}
            onBlur={(event) => {
                // The person went somewhere else.
                if (event.relatedTarget !== null && !event.currentTarget.contains(event.relatedTarget)) {
                    holdsFocus.current = false;
                }
            }}
            className="grid grid-cols-[14px_minmax(0,1fr)_auto] items-start gap-x-2.5 px-3.5 py-2"
            data-testid={`copy-${copy.name}`}
        >
            <span className="mt-[2px]">
                <Icon size={14} className={className} aria-hidden="true" />
                <span className="sr-only">{label}</span>
            </span>
            <span className="min-w-0">
                <span className="block truncate" title={copy.name}>{copy.name}</span>
                {copy.error !== null && <span className="block text-[12px] text-fail">{copy.error}</span>}
                {/* Always here, so a screen reader hears what a try answers. */}
                <span role="status" className="block text-[12px] text-fail" data-testid="retry-answer">
                    {retryFailure !== null && <span className="block">{retryFailure}</span>}
                    {refusal !== null && <span className="block">{refusal}</span>}
                </span>
                {note !== null && <span className="block text-[12px] text-muted">{note}</span>}
                {waitingRun !== null && <PendingAction run={waitingRun} status="Waiting for the copy to start" />}
            </span>
            <span className="flex items-center gap-2 text-right text-[12px] text-muted">
                {!isStarting && copyWhen(copy)}
                {(copy.state === 'failed' || isStarting) && (
                    <Button icon={<RefreshCw size={12} />} pending={isStarting} onClick={tryAgain} aria-label={`${isStarting ? 'Starting' : 'Try again'}: ${copy.name}`}>
                        {isStarting ? 'Starting' : 'Try again'}
                    </Button>
                )}
            </span>
        </li>
    );
}

function summary(server: Server, { ready, total }: { ready: number; total: number }): string {
    if (total === 0) {
        return 'There are none yet. Yak copies the first one when a repository finishes its setup.';
    }

    return `${ready} of ${total} ${server.state === 'unreachable' ? 'were' : 'are'} ready on this server.`;
}

/** The templates of one runner. Members get the counts only, so `copies` is null for them. */
export function Templates({ server, copies }: { server: Server; copies: TemplateCopy[] | null }) {
    const [chosen, setChosen] = useState<boolean | null>(null);
    const [showsAll, setShowsAll] = useState(false);
    const [tried, setTried] = useState<ReadonlySet<number>>(() => new Set());
    const counts = server.templates ?? { ready: 0, total: 0 };
    const list = copies ?? [];
    const isOpen = chosen ?? list.some((copy) => copy.state !== 'ready');
    const { shown, waiting } = showsAll ? { shown: list, waiting: 0 } : shortList(list, tried);

    return (
        <section className="flex flex-col gap-2" data-testid="templates">
            <div className="flex flex-wrap items-baseline gap-x-3">
                <h2 className="text-[14px] font-semibold text-body">Templates</h2>
                <span className="text-[12.5px] text-muted">{summary(server, counts)}</span>
                {list.length > 0 && (
                    <button type="button" className="text-[12.5px] text-accent-text hover:underline" aria-expanded={isOpen} onClick={() => setChosen(!isOpen)}>
                        {isOpen ? 'Hide list' : 'Show list'}
                    </button>
                )}
            </div>
            {server.state === 'preparing' && counts.total > 0 && (
                <div className="h-[5px] max-w-[340px] overflow-hidden rounded-[3px] bg-panel-2" aria-hidden="true">
                    <i className="block h-full rounded-[3px] bg-info" style={{ width: `${(counts.ready / counts.total) * 100}%` }} />
                </div>
            )}
            <Fold isOpen={isOpen && list.length > 0}>
                <Card>
                    <ul className="divide-y divide-hair">
                        {/* The list stays open after a try, also when nothing is left to look at, so its answer stays. */}
                        {shown.map((copy) => <CopyRow key={copy.id} copy={copy} server={server} onTry={() => { setChosen(true); setTried((ids) => new Set(ids).add(copy.id)); }} />)}
                        {waiting > 0 && (
                            <li className="grid grid-cols-[14px_minmax(0,1fr)_auto] items-center gap-x-2.5 px-3.5 py-2" data-testid="more-waiting">
                                <Clock size={14} className="text-faint" aria-hidden="true" />
                                <span>{waiting} more</span>
                                <span className="text-[12px] text-muted">Waiting</span>
                            </li>
                        )}
                    </ul>
                    {shown.length < list.length && (
                        <div className="border-t border-hair px-3.5 py-2">
                            <Button onClick={() => setShowsAll(true)}>Show all {list.length}</Button>
                        </div>
                    )}
                </Card>
            </Fold>
        </section>
    );
}
