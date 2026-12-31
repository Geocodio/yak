import { Button } from '@geocodio/console-ui';
import { Link, router, usePage, usePoll } from '@inertiajs/react';
import { useState } from 'react';
import type { WaitingForPlace } from '@/types/redesign';
import type { ThreadNotice, ThreadWaiting } from '@/types/threads';
import { useDocsUrl } from '@/lib/docsUrl';
import { runNext, show } from '@/routes/threads';
import { minutesLeft, rowState, waitingRows, waitingText } from './waitingText';

const ROWS_SHOWN = 5;

/** A green dot while a turn runs; a ring that fills up while the sandbox is idle, full when it frees. */
function StateMark({ slot, grace }: { slot: ThreadWaiting['slots'][number]; grace: number }) {
    if (slot.state === 'running') {
        return (
            <span className="flex size-3.5 shrink-0 items-center justify-center" aria-hidden>
                <span className="size-2 rounded-pill bg-ok" />
            </span>
        );
    }

    const filled = grace > 0 ? 100 - (minutesLeft(slot, grace) / grace) * 100 : 100;

    return (
        <svg viewBox="0 0 14 14" className="size-3.5 shrink-0 -rotate-90" fill="none" strokeWidth="2.5" aria-hidden>
            <circle cx="7" cy="7" r="5.5" className="stroke-hair" />
            <circle cx="7" cy="7" r="5.5" className="stroke-warn" pathLength={100} strokeDasharray={`${filled} 100`} />
        </svg>
    );
}

function WaitingRow({ slot, grace }: { slot: ThreadWaiting['slots'][number]; grace: number }) {
    return (
        <li className="relative flex min-h-8 items-center gap-2.5 px-4 text-[13px] has-[a]:hover:bg-panel-2 max-sm:min-h-11" data-testid="waiting-row" data-state={slot.state}>
            <StateMark slot={slot} grace={grace} />
            {slot.threadId === null ? (
                <span className="min-w-0 flex-1 truncate text-muted">A thread you cannot open</span>
            ) : (
                <Link
                    href={show.url(slot.threadId)}
                    title={slot.title ?? undefined}
                    className="min-w-0 flex-1 truncate text-body underline-offset-2 after:absolute after:inset-0 hover:text-accent-text hover:underline focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-brand"
                >
                    {slot.title ?? 'Untitled'}
                </Link>
            )}
            {slot.isMine && <span className="shrink-0 rounded-pill bg-panel-2 px-2 py-px text-[11px] text-muted">Yours</span>}
            <span className="shrink-0 text-muted tabular-nums">{rowState(slot, grace)}</span>
        </li>
    );
}

function RunNextButton({ threadId, onFailed }: { threadId: string; onFailed: (hasFailed: boolean) => void }) {
    const [isPressing, setIsPressing] = useState(false);
    const fail = () => {
        onFailed(true);

        return false;
    };

    const press = () => {
        onFailed(false);
        router.post(runNext.url(threadId), {}, { preserveScroll: true, onStart: () => setIsPressing(true), onNetworkError: fail, onHttpException: fail, onFinish: () => setIsPressing(false) });
    };

    return (
        <Button variant="secondary" className="shrink-0 max-sm:h-11 max-sm:w-full" onClick={press} pending={isPressing} aria-label="Run this thread next" data-testid="waiting-run-next">
            Run next
        </Button>
    );
}

/** The conversation card for waiting_for_account and waiting_for_sandbox: the place in line, when it starts, and the threads it waits for. */
export function WaitingCard({ notice, threadId, readonly = false }: { notice: ThreadNotice; threadId: string; readonly?: boolean }) {
    const place = usePage<{ waitingForPlace?: WaitingForPlace | null }>().props.waitingForPlace ?? null;
    const [isExpanded, setIsExpanded] = useState(false);
    const [hasFailed, setHasFailed] = useState(false);
    const isAccount = notice.kind === 'waiting_for_account';
    const docsUrl = useDocsUrl('threads/');
    // The times in the card change while the thread waits, so the notice reloads once a minute.
    usePoll(60_000, { only: ['notice', 'waitingForPlace'] });

    const waiting = notice.waiting;
    const text = waiting === null ? null : waitingText(waiting, notice.kind, place);
    const rows = waiting === null ? [] : waitingRows(waiting);
    const canRunNext = !isAccount && !readonly && place?.canRunNext === true;

    return (
        <div className="overflow-hidden rounded-card border border-hair bg-panel" data-testid="thread-notice" data-kind={notice.kind}>
            <div className="flex items-start justify-between gap-3 p-4 max-sm:flex-col max-sm:items-stretch">
                <div className="min-w-0">
                    <p className="text-[15px] font-semibold text-body" role="status" data-testid="waiting-place">{text?.title ?? notice.title}</p>
                    <p className="mt-0.5 max-w-[64ch] text-[13px] text-muted" data-testid="waiting-estimate">{text?.detail ?? notice.body}</p>
                    {hasFailed && canRunNext && <p className="mt-1 text-[13px] text-fail" role="alert">This thread did not move up. Check your connection and try again.</p>}
                </div>
                {canRunNext && <RunNextButton threadId={threadId} onFailed={setHasFailed} />}
            </div>
            {waiting !== null && rows.length > 0 && (
                <ul className="border-t border-hair py-1.5" aria-label={isAccount ? 'Running on this account' : 'Awake sandboxes'} data-testid="waiting-rows">
                    {(isExpanded ? rows : rows.slice(0, ROWS_SHOWN)).map((slot, index) => <WaitingRow key={slot.threadId ?? `closed-${index}`} slot={slot} grace={waiting.idleGraceMinutes} />)}
                </ul>
            )}
            {waiting !== null && text !== null && (
                <div className="flex flex-wrap items-center justify-between gap-x-3 border-t border-hair px-4 py-2 text-[13px] text-muted">
                    <span className="flex items-center gap-2">
                        <span data-testid="waiting-count">{text.count}</span>
                        {rows.length > ROWS_SHOWN && (
                            <button type="button" className="cursor-pointer font-medium text-body hover:underline max-sm:min-h-11" aria-expanded={isExpanded} onClick={() => setIsExpanded(!isExpanded)} data-testid="waiting-show-more">
                                {isExpanded ? 'Show fewer' : `Show ${rows.length - ROWS_SHOWN} more`}
                            </button>
                        )}
                    </span>
                    <a href={docsUrl} target="_blank" rel="noreferrer" className="underline underline-offset-2 hover:text-body max-sm:py-2.5">
                        {isAccount ? 'About account limits' : waiting.ownSlotsCap !== null ? 'Why there is a share' : 'How sandbox capacity works'}
                    </a>
                </div>
            )}
        </div>
    );
}
