import { Menu as BaseMenu } from '@base-ui/react/menu';
import { Popover } from '@base-ui/react/popover';
import { Button, Sheet, cn } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { ChevronDown, Ellipsis, ExternalLink, Loader2, Plus, Search, SquareCheck } from 'lucide-react';
import { useState, type RefObject } from 'react';
import { SmoothHeight } from '@/components/SmoothHeight';
import { JobFailure } from '@/components/async/JobFailure';
import { PendingAction } from '@/components/async/PendingAction';
import { useThreadRuns } from '@/components/threads/actions/threadActionRuns';
import { useLinearAnswer } from '@/components/threads/linear/useLinearAnswer';
import { useKeyboardOffset } from '@/lib/useKeyboardOffset';
import { stateDotClass, ticketCountLabel } from '@/lib/linearIssues';
import { create, destroy, search, store } from '@/routes/threads/linear-issues';
import type { ActionRun } from '@/types/async';
import type { LinearIssueLink, LinearIssueLinks, LinearIssueSearchResult } from '@/types/threads';

const SEARCH_DEBOUNCE_MS = 250;
const LINK_KIND = 'linear-issue.link:';

/** The links that run or failed, each with what the person asked for, such as ENG-123 or an address. */
export function useLinkRuns(): { reference: string; run: ActionRun }[] {
    return Object.entries(useThreadRuns()).flatMap(([kind, run]) => (kind.startsWith(LINK_KIND) && (run.status === 'pending' || run.status === 'failed') ? [{ reference: kind.slice(LINK_KIND.length), run }] : []));
}

function StateDot({ stateType }: { stateType: string | null }) {
    return <span aria-hidden className={cn('inline-block size-2 shrink-0 rounded-pill', stateDotClass(stateType))} />;
}

function SearchPanel({ threadId, linkedIdentifiers, onPicked }: { threadId: string; linkedIdentifiers: string[]; onPicked: () => void }) {
    const [text, setText] = useState('');
    const query = text.trim();
    // Asked 250 ms after the last key.
    const { answer, retry } = useLinearAnswer<LinearIssueSearchResult[]>(query === '' ? null : search.url(threadId, { query: { q: query } }), { delayMs: SEARCH_DEBOUNCE_MS });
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
                    className="h-8 min-w-0 flex-1 bg-transparent text-[13px] max-lg:h-11 max-lg:text-[16px] text-body outline-none placeholder:text-faint"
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
                                    <button type="button" onClick={() => pick(result)} className="grid w-full cursor-pointer grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2 rounded-control px-2 py-1.5 text-left hover:bg-panel-2 max-lg:min-h-11" data-testid={`linear-result-${result.identifier}`}>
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

/** The linked tickets, the search for another and the button that creates one, for the header's popover and the phone's sheet. */
function LinearTicketsDetails({ data, threadId, onDone }: { data: LinearIssueLinks; threadId: string; onDone: () => void }) {
    const [isLinkingAnother, setIsLinkingAnother] = useState(false);
    const linkRuns = useLinkRuns();
    const { issues, canEdit, canCreate } = data;
    const isSearching = canEdit && (issues.length === 0 || isLinkingAnother);

    const createTicket = () => {
        onDone();
        router.post(create.url(threadId), {}, { preserveScroll: true });
    };

    return (
        <>
            {issues.length > 0 && (
                <ul className="m-0 flex list-none flex-col px-1.5 pb-1.5">
                    {issues.map((issue) => (
                        <TicketRow key={issue.rowId} threadId={threadId} issue={issue} canEdit={canEdit} />
                    ))}
                </ul>
            )}
            {linkRuns.map(({ reference, run }) => (
                <div key={reference} className={run.status === 'failed' ? 'px-1.5 pb-1.5' : 'px-3.5 pb-2.5'}>
                    {run.status === 'pending' && <PendingAction run={run} status={`Linking ${reference}`} />}
                    {run.status === 'failed' && <JobFailure title={`Could not link ${reference}`} message={run.message} />}
                </div>
            ))}
            {isSearching && <SearchPanel threadId={threadId} linkedIdentifiers={issues.map((issue) => issue.identifier)} onPicked={() => setIsLinkingAnother(false)} />}
            {canEdit && (!isSearching || canCreate) && (
                <div className="flex flex-wrap items-center gap-2 border-t border-hair px-3.5 py-2.5">
                    {!isSearching && (
                        <Button variant="secondary" icon={<Search size={13} />} onClick={() => setIsLinkingAnother(true)} className="max-lg:h-10" data-testid="linear-link-another">
                            Link another ticket
                        </Button>
                    )}
                    {canCreate && (
                        <Button variant={issues.length === 0 ? 'primary' : 'secondary'} icon={<Plus size={13} />} onClick={createTicket} className="max-lg:h-10" data-testid="linear-create">
                            Create Linear ticket
                        </Button>
                    )}
                </div>
            )}
        </>
    );
}

/** The same below `lg`, opened from the thread's menu while no ticket is linked. */
export function LinearTicketsSheet({ open, onOpenChange, data, threadId }: { open: boolean; onOpenChange: (open: boolean) => void; data: LinearIssueLinks; threadId: string }) {
    const keyboardOffset = useKeyboardOffset();

    return (
        <Sheet open={open} onOpenChange={onOpenChange} side="bottom" title="Linear tickets" hideTitle className="rounded-t-[18px] px-0 pt-2 sm:max-w-[32rem] sm:border-x" style={{ marginBottom: keyboardOffset }} data-testid="linear-tickets-sheet">
            <h2 className="m-0 px-4 pb-2.5 text-[16px] font-semibold text-body">Link a Linear ticket</h2>
            <div className="min-h-0 overflow-y-auto overscroll-contain px-1.5 pb-[max(0.75rem,env(safe-area-inset-bottom))] text-[15px]">
                <LinearTicketsDetails data={data} threadId={threadId} onDone={() => onOpenChange(false)} />
            </div>
        </Sheet>
    );
}

type PopupProps = { data: LinearIssueLinks; threadId: string; /** What the list stands under; the button that opens it without it. */ anchor?: RefObject<HTMLElement | null>; onDone: () => void };

function LinearTicketsPopup({ anchor, ...details }: PopupProps) {
    return (
        <Popover.Portal>
            <Popover.Positioner side="bottom" align="end" anchor={anchor} sideOffset={6} className="z-50 outline-none">
                <Popover.Popup className="ui-floating w-[26rem] max-w-[calc(100vw-24px)] rounded-card border border-hair bg-panel text-[13px] text-body shadow-overlay outline-none" data-testid="linear-tickets-popup">
                    <Popover.Title className="m-0 px-3.5 pb-2 pt-3 text-[13px] font-semibold">Linear tickets</Popover.Title>
                    <SmoothHeight>
                        <LinearTicketsDetails {...details} />
                    </SmoothHeight>
                </Popover.Popup>
            </Popover.Positioner>
        </Popover.Portal>
    );
}

/** The search for the first ticket under the thread's menu, which closes as it opens this. */
export function LinearTicketsPopover({ open, onOpenChange, ...popup }: Omit<PopupProps, 'onDone'> & { open: boolean; onOpenChange: (open: boolean) => void }) {
    return (
        <Popover.Root open={open} onOpenChange={onOpenChange}>
            <LinearTicketsPopup {...popup} onDone={() => onOpenChange(false)} />
        </Popover.Root>
    );
}

/**
 * The header button of the Linear tickets linked to a thread and its sub-threads: the count, one dot for each, and a
 * list that links to Linear. Before the first ticket is linked it says how that goes.
 */
export function LinearTicketsButton({ data, threadId, className, testId = 'thread-header-linear-tickets' }: { data: LinearIssueLinks; threadId: string; className?: string; testId?: string }) {
    const [isOpen, setIsOpen] = useState(false);
    const [link] = useLinkRuns();
    const { issues } = data;
    const label = issues.length > 0 || link === undefined ? ticketCountLabel(issues.length) : `${link.run.status === 'pending' ? 'Linking' : 'Could not link'} ${link.reference}`;
    const [number, noun] = issues.length === 0 ? [null, label] : label.split(/ (?=tickets?$)/);

    return (
        <Popover.Root
            open={isOpen}
            onOpenChange={setIsOpen}
        >
            <Popover.Trigger
                aria-label={`${label}. Show the list`}
                data-testid={testId}
                className={cn('inline-flex h-8 shrink-0 cursor-pointer items-center gap-2 rounded-[8px] border border-hair bg-panel px-3 text-[13px] font-medium text-body transition-colors duration-150 hover:bg-panel-2 motion-reduce:transition-none', className)}
            >
                <SquareCheck size={13} aria-hidden />
                <span className="tnum max-w-[14rem] truncate">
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
                <ChevronDown size={13} aria-hidden className="text-muted" />
            </Popover.Trigger>
            <LinearTicketsPopup data={data} threadId={threadId} onDone={() => setIsOpen(false)} />
        </Popover.Root>
    );
}
