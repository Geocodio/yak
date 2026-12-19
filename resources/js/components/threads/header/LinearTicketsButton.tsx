import { Menu as BaseMenu } from '@base-ui/react/menu';
import { Popover } from '@base-ui/react/popover';
import { Button, cn } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { ChevronDown, Ellipsis, ExternalLink, Loader2, Plus, Search, SquareCheck } from 'lucide-react';
import { useEffect, useState } from 'react';
import { JobFailure } from '@/components/async/JobFailure';
import { PendingAction } from '@/components/async/PendingAction';
import { useThreadRuns } from '@/components/threads/actions/threadActionRuns';
import { stateDotClass, ticketCountLabel } from '@/lib/linearIssues';
import { create, destroy, search, store } from '@/routes/threads/linear-issues';
import type { LinearIssueLink, LinearIssueLinks, LinearIssueSearch, LinearIssueSearchResult } from '@/types/threads';

const SEARCH_DEBOUNCE_MS = 250;
const SEARCH_RETRY_MS = 1500;
const SEARCH_MAX_TRIES = 10;
const LINK_KIND = 'linear-issue.link';

function StateDot({ stateType }: { stateType: string | null }) {
    return <span aria-hidden className={cn('inline-block size-2 shrink-0 rounded-pill', stateDotClass(stateType))} />;
}

/** The answer of the search for the typed text: asked 250 ms after the last key, and again while Linear has not answered yet. */
function useLinearSearch(threadId: string, text: string): { answer: LinearIssueSearch | null; retry: () => void } {
    const [answer, setAnswer] = useState<LinearIssueSearch | null>(null);
    const [attempt, setAttempt] = useState(0);
    const query = text.trim();

    useEffect(() => {
        if (query === '') {
            setAnswer(null);

            return undefined;
        }

        let isCurrent = true;
        let tries = 0;
        let timer: ReturnType<typeof setTimeout>;
        const controller = new AbortController();
        const ask = () => {
            tries += 1;
            fetch(search.url(threadId, { query: { q: query } }), { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal })
                .then((response) => response.json() as Promise<LinearIssueSearch>)
                .then((next) => {
                    if (!isCurrent) {
                        return;
                    }

                    const isWaiting = next.state === 'loading' || (next.state === 'refreshing' && next.data === null);

                    if (isWaiting && tries >= SEARCH_MAX_TRIES) {
                        setAnswer({ state: 'unreachable', data: null, updatedAt: null, error: null });
                    } else {
                        setAnswer(next);
                        if (isWaiting) {
                            timer = setTimeout(ask, SEARCH_RETRY_MS);
                        }
                    }
                })
                .catch(() => isCurrent && setAnswer({ state: 'unreachable', data: null, updatedAt: null, error: null }));
        };
        setAnswer({ state: 'loading', data: null, updatedAt: null, error: null });
        timer = setTimeout(ask, SEARCH_DEBOUNCE_MS);

        return () => {
            isCurrent = false;
            controller.abort();
            clearTimeout(timer);
        };
    }, [threadId, query, attempt]);

    return { answer, retry: () => setAttempt((value) => value + 1) };
}

function SearchPanel({ threadId, linkedIdentifiers, onPicked }: { threadId: string; linkedIdentifiers: string[]; onPicked: () => void }) {
    const [text, setText] = useState('');
    const { answer, retry } = useLinearSearch(threadId, text);
    const results: LinearIssueSearchResult[] = (answer?.data ?? []).filter((result) => !linkedIdentifiers.includes(result.identifier));

    const pick = (result: LinearIssueSearchResult) => {
        router.post(store.url(threadId), { issue: result.identifier }, { preserveScroll: true });
        onPicked();
    };

    return (
        <div className="px-1.5 pb-1.5">
            <label className="flex items-center gap-2 rounded-control border border-hair bg-app px-2.5 focus-within:border-info">
                <Search size={13} aria-hidden className="shrink-0 text-faint" />
                <input
                    aria-label="Search Linear tickets"
                    placeholder="Search, or paste ENG-123 or a link"
                    value={text}
                    onChange={(event) => setText(event.target.value)}
                    className="h-8 min-w-0 flex-1 bg-transparent text-[13px] text-body outline-none placeholder:text-faint"
                    data-testid="linear-search-input"
                    autoFocus
                />
            </label>
            {answer !== null && (
                <div className="mt-1.5" data-testid="linear-search-results">
                    {answer.state === 'loading' || (answer.state === 'refreshing' && answer.data === null) ? (
                        <div role="status" className="flex items-center gap-2 px-2 py-1.5 text-[12.5px] text-muted" data-testid="linear-search-loading">
                            <Loader2 size={13} className="animate-spin motion-reduce:animate-none" aria-hidden />
                            Searching Linear
                        </div>
                    ) : answer.state === 'unreachable' && answer.data === null ? (
                        <div role="status" className="flex items-center gap-2 px-2 py-1.5 text-[12.5px] text-warn" data-testid="linear-search-unreachable">
                            <span className="min-w-0 flex-1">Could not reach Linear.</span>
                            <Button variant="secondary" onClick={retry}>
                                Try again
                            </Button>
                        </div>
                    ) : results.length === 0 ? (
                        <p className="m-0 px-2 py-1.5 text-[12.5px] text-muted" data-testid="linear-search-empty">
                            No tickets found
                        </p>
                    ) : (
                        <ul className="m-0 flex list-none flex-col p-0">
                            {results.map((result) => (
                                <li key={result.identifier}>
                                    <button type="button" onClick={() => pick(result)} className="grid w-full cursor-pointer grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2 rounded-control px-2 py-1.5 text-left hover:bg-panel-2" data-testid={`linear-result-${result.identifier}`}>
                                        <span className="flex min-w-0 items-center gap-1.5">
                                            <StateDot stateType={result.stateType} />
                                            <span className="tnum shrink-0 font-mono text-[12.5px]">{result.identifier}</span>
                                            <span className="truncate">{result.title}</span>
                                        </span>
                                        <span className="max-w-[9rem] truncate text-[12px] text-muted">{result.stateName}</span>
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}

function TicketRow({ threadId, issue, canEdit }: { threadId: string; issue: LinearIssueLink; canEdit: boolean }) {
    const run = useThreadRuns()[`linear-issue.unlink:${issue.rowId}`];
    const detail = [issue.stateName, issue.assigneeName].filter((part): part is string => part !== null).join(' · ');
    const unlink = () => router.delete(destroy.url({ thread: threadId, row: issue.rowId }), { preserveScroll: true });

    return (
        <li>
            <div className="flex items-center gap-1">
                <a href={issue.url} target="_blank" rel="noreferrer" className="grid min-w-0 flex-1 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2 rounded-control px-2 py-1.5 hover:bg-panel-2" data-testid={`linear-ticket-${issue.identifier}`}>
                    <span className="min-w-0">
                        <span className="flex items-center gap-1.5">
                            <StateDot stateType={issue.stateType} />
                            <span className="tnum shrink-0 font-mono text-[12.5px]">{issue.identifier}</span>
                            <span className="truncate">{issue.title}</span>
                        </span>
                        <span className="block truncate pl-3.5 text-[12px] text-muted">{detail}</span>
                    </span>
                    <ExternalLink size={13} aria-hidden className="text-faint" />
                </a>
                {/* The raw Base UI Menu: console-ui's Menu positioner has no z-index, so it would render under this popover. */}
                {canEdit && run?.status !== 'pending' && (
                    <BaseMenu.Root>
                        <BaseMenu.Trigger
                            aria-label={`More for ${issue.identifier}`}
                            className="grid size-7 shrink-0 cursor-pointer place-items-center rounded-control text-muted hover:bg-panel-2 hover:text-body max-sm:size-9"
                            data-testid={`linear-unlink-${issue.identifier}`}
                        >
                            <Ellipsis size={14} aria-hidden />
                        </BaseMenu.Trigger>
                        <BaseMenu.Portal>
                            <BaseMenu.Positioner align="end" sideOffset={4} className="z-[60] outline-none">
                                <BaseMenu.Popup className="ui-floating min-w-[140px] rounded-card border border-hair bg-panel p-1 shadow-overlay">
                                    <BaseMenu.Item onClick={unlink} className="flex cursor-pointer items-center rounded-control px-2.5 py-1.5 text-[13px] text-body outline-none data-[highlighted]:bg-panel-2">
                                        Unlink
                                    </BaseMenu.Item>
                                </BaseMenu.Popup>
                            </BaseMenu.Positioner>
                        </BaseMenu.Portal>
                    </BaseMenu.Root>
                )}
            </div>
            {run?.status === 'pending' && (
                <div className="px-2 pb-1.5">
                    <PendingAction run={run} status="Unlinking the ticket" />
                </div>
            )}
            {run?.status === 'failed' && (
                <div className="px-2 pb-1.5">
                    <JobFailure title="Could not unlink the ticket" message={run.message} onRetry={unlink} />
                </div>
            )}
        </li>
    );
}

/**
 * The header button of the Linear tickets linked to a thread and its sub-threads: the count, one dot for each, and a
 * list that links to Linear. Without tickets the list is a search, and a ticket can be created from the chat.
 */
export function LinearTicketsButton({ data, threadId, className, testId = 'thread-header-linear-tickets' }: { data: LinearIssueLinks; threadId: string; className?: string; testId?: string }) {
    const [isOpen, setIsOpen] = useState(false);
    const [isLinkingAnother, setIsLinkingAnother] = useState(false);
    const runs = useThreadRuns();
    const linkRuns = Object.entries(runs).filter(([kind, run]) => kind.startsWith(`${LINK_KIND}:`) && (run.status === 'pending' || run.status === 'failed'));
    const { issues, canEdit, canCreate } = data;
    const label = ticketCountLabel(issues.length);
    const [number, noun] = issues.length === 0 ? [null, label] : label.split(/ (?=tickets?$)/);
    const isSearching = canEdit && (issues.length === 0 || isLinkingAnother);

    const createTicket = () => {
        setIsOpen(false);
        router.post(create.url(threadId), {}, { preserveScroll: true });
    };

    return (
        <Popover.Root
            open={isOpen}
            onOpenChange={(open) => {
                setIsOpen(open);
                setIsLinkingAnother(false);
            }}
        >
            <Popover.Trigger
                aria-label={`${label}. Show the list`}
                title={issues.length === 0 ? label : undefined}
                data-testid={testId}
                className={cn('inline-flex h-8 shrink-0 cursor-pointer items-center gap-2 rounded-[8px] border border-hair bg-panel px-3 text-[13px] font-medium text-body transition-colors duration-150 hover:bg-panel-2 motion-reduce:transition-none', issues.length === 0 && '@max-[80rem]:w-8 @max-[80rem]:justify-center @max-[80rem]:gap-0 @max-[80rem]:px-0', className)}
            >
                {issues.length === 0 ? <Plus size={13} aria-hidden data-testid="linear-plus-icon" /> : <SquareCheck size={13} aria-hidden />}
                <span className={cn('tnum whitespace-nowrap', number === null && '@max-[80rem]:sr-only')}>
                    {number ?? noun}
                    {number !== null && noun !== undefined && <span className="sm:@max-[50rem]:hidden"> {noun}</span>}
                </span>
                {issues.length > 0 && (
                    <span className="inline-flex items-center gap-1" aria-hidden>
                        {issues.slice(0, 8).map((issue) => (
                            <StateDot key={issue.rowId} stateType={issue.stateType} />
                        ))}
                    </span>
                )}
                <ChevronDown size={13} aria-hidden className={cn('text-muted', issues.length === 0 && '@max-[80rem]:hidden')} />
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Positioner side="bottom" align="end" sideOffset={6} className="z-50 outline-none">
                    <Popover.Popup className="ui-floating w-[26rem] max-w-[calc(100vw-24px)] rounded-card border border-hair bg-panel text-[13px] text-body shadow-overlay outline-none" data-testid="linear-tickets-popup">
                        <Popover.Title className="m-0 px-3.5 pb-2 pt-3 text-[13px] font-semibold">Linear tickets</Popover.Title>
                        {issues.length > 0 && (
                            <ul className="m-0 flex list-none flex-col px-1.5 pb-1.5">
                                {issues.map((issue) => (
                                    <TicketRow key={issue.rowId} threadId={threadId} issue={issue} canEdit={canEdit} />
                                ))}
                            </ul>
                        )}
                        {linkRuns.map(([kind, run]) => (
                            <div key={kind} className={run.status === 'failed' ? 'px-1.5 pb-1.5' : 'px-3.5 pb-2.5'}>
                                {run.status === 'pending' && <PendingAction run={run} status={`Linking ${kind.slice(LINK_KIND.length + 1)}`} />}
                                {run.status === 'failed' && <JobFailure title={`Could not link ${kind.slice(LINK_KIND.length + 1)}`} message={run.message} />}
                            </div>
                        ))}
                        {isSearching && <SearchPanel threadId={threadId} linkedIdentifiers={issues.map((issue) => issue.identifier)} onPicked={() => setIsLinkingAnother(false)} />}
                        {canEdit && (!isSearching || canCreate) && (
                            <div className="flex flex-wrap items-center gap-2 border-t border-hair px-3.5 py-2.5">
                                {!isSearching && (
                                    <Button variant="secondary" icon={<Search size={13} />} onClick={() => setIsLinkingAnother(true)} data-testid="linear-link-another">
                                        Link another ticket
                                    </Button>
                                )}
                                {canCreate && (
                                    <Button variant={issues.length === 0 ? 'primary' : 'secondary'} icon={<Plus size={13} />} onClick={createTicket} data-testid="linear-create">
                                        Create Linear ticket
                                    </Button>
                                )}
                            </div>
                        )}
                    </Popover.Popup>
                </Popover.Positioner>
            </Popover.Portal>
        </Popover.Root>
    );
}
