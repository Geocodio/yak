import { router } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { Check, CircleAlert, Clock, Loader2, RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { Card } from '@/components/accounts/AccountsSection';
import { PendingAction } from '@/components/async/PendingAction';
import { clockTime, formatAgo } from '@/lib/format';
import { retry } from '@/routes/servers/copies';
import type { Server, TemplateCopy } from '@/types/servers';
import { shortList } from './serverRules';

const ICONS: Record<TemplateCopy['state'], { icon: typeof Check; className: string; label: string }> = {
    ready: { icon: Check, className: 'text-ok', label: 'Ready' },
    copying: { icon: Loader2, className: 'animate-spin text-info motion-reduce:animate-none', label: 'Copying' },
    pending: { icon: Clock, className: 'text-faint', label: 'Waiting' },
    deleting: { icon: Clock, className: 'text-faint', label: 'Deleting' },
    failed: { icon: CircleAlert, className: 'text-fail', label: 'Failed' },
};

function when(copy: TemplateCopy): string {
    switch (copy.state) {
        case 'ready':
            return copy.at === null ? 'Ready' : formatAgo(copy.at);
        case 'copying': {
            if (copy.at === null) {
                return 'Copying';
            }

            const seconds = Math.max(0, Math.round((Date.now() - Date.parse(copy.at)) / 1000));

            return `Copying for ${seconds < 60 ? `${seconds} s` : `${Math.floor(seconds / 60)} min`}`;
        }
        case 'pending':
            return 'Waiting';
        case 'deleting':
            return 'Deleting';
        case 'failed':
            return '';
    }
}

function failedNote(copy: TemplateCopy, server: Server): string {
    const tried = copy.attempts > 0 ? `Tried ${copy.attempts} ${copy.attempts === 1 ? 'time' : 'times'}. ` : '';

    if (server.state === 'unreachable' || server.state === 'never') {
        return `${tried}Yak tries again when it is back.`;
    }

    const next = copy.nextTryAt !== null && Date.parse(copy.nextTryAt) > Date.now() ? `at ${clockTime(copy.nextTryAt)}` : 'soon';

    return `${tried}Yak tries again ${next}.`;
}

function CopyRow({ copy, server, onTry }: { copy: TemplateCopy; server: Server; onTry: () => void }) {
    const [isSending, setIsSending] = useState(false);
    const [refusal, setRefusal] = useState<string | null>(null);
    const { icon: Icon, className, label } = ICONS[copy.state];
    const isStarting = isSending || copy.retry?.status === 'pending';
    const note = copy.state === 'failed' ? failedNote(copy, server) : copy.note;
    const retryFailure = copy.state === 'failed' && copy.retry?.status === 'failed' && copy.retry.message !== copy.error ? copy.retry.message : null;

    const tryAgain = () => {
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
                router.reload();

                return false;
            },
            onFinish: () => setIsSending(false),
        });
    };

    return (
        <li className="grid grid-cols-[14px_minmax(0,1fr)_auto] items-start gap-x-2.5 px-3.5 py-2" data-testid={`copy-${copy.name}`}>
            <span className="mt-[2px]">
                <Icon size={14} className={className} aria-hidden="true" />
                <span className="sr-only">{label}</span>
            </span>
            <span className="min-w-0">
                <span className="block truncate">{copy.name}</span>
                {copy.error !== null && <span className="block text-[12px] text-fail">{copy.error}</span>}
                {retryFailure !== null && <span className="block text-[12px] text-fail">{retryFailure}</span>}
                {refusal !== null && <span className="block text-[12px] text-fail" role="alert">{refusal}</span>}
                {note !== null && <span className="block text-[12px] text-muted">{note}</span>}
                {copy.retry !== null && <PendingAction run={copy.retry} status="Waiting for the copy to start" />}
            </span>
            <span className="flex items-center gap-2 text-right text-[12px] text-muted">
                {!isStarting && when(copy)}
                {(copy.state === 'failed' || isStarting) && (
                    <Button icon={<RefreshCw size={12} />} pending={isStarting} onClick={tryAgain}>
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
    const counts = server.templates ?? { ready: 0, total: 0 };
    const list = copies ?? [];
    const isOpen = chosen ?? list.some((copy) => copy.state !== 'ready');
    const shown = showsAll ? list : shortList(list);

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
            {isOpen && list.length > 0 && (
                <Card>
                    <ul className="divide-y divide-hair">
                        {/* The list stays open after a try, also when nothing is left to look at, so its answer stays. */}
                        {shown.map((copy) => <CopyRow key={copy.id} copy={copy} server={server} onTry={() => setChosen(true)} />)}
                    </ul>
                    {shown.length < list.length && (
                        <div className="border-t border-hair px-3.5 py-2">
                            <Button onClick={() => setShowsAll(true)}>Show all {list.length}</Button>
                        </div>
                    )}
                </Card>
            )}
        </section>
    );
}
