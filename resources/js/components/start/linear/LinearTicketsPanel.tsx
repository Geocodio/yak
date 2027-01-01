import { router, usePage } from '@inertiajs/react';
import { Button, Menu, Sheet, cn } from '@geocodio/console-ui';
import { ChevronDown, CircleCheck, ExternalLink, FilterX, Inbox, MessageSquare, RefreshCw, Unplug, UserSearch, WifiOff, X } from 'lucide-react';
import { useLayoutEffect, useRef, useState, type CSSProperties, type KeyboardEvent, type ReactNode } from 'react';
import { useLiveProps } from '@/components/async/useLiveProps';
import { formatAgo } from '@/lib/format';
import { detailsSubmenu, filterField, filterSubmenu, groupSubmenu, sortSubmenu, type MenuSection } from '@/components/viewMenu/menuSpec';
import { ViewMenu } from '@/components/viewMenu/ViewMenu';
import { SCOPE_LABELS, cycleLine, cycleNames, isCutOff, isDone, isReadyToStart, scopeChoices, scopeOf, teamsOf, ticketsIn, type TicketScope } from '@/lib/linearTickets';
import { DETAIL_LABELS, FILTER_FIELDS, GROUPING_LABELS, NO_FILTERS, ORDER_LABELS, filterNames, filterOptions, isFolded, narrowTickets, nested, shownTickets, threadCount, ticketGroups, type TicketGroup, type TicketOrder, type TicketPart } from '@/lib/linearTicketView';
import { redirect as connectLinear } from '@/routes/auth/linear';
import { linearTickets as linearTicketsRoute } from '@/routes/threads';
import { show as showTicket } from '@/routes/threads/linear-tickets';
import type { LinearTicket, LinearTicketsData } from '@/types/linear';
import type { PageProps } from '@/types/shared';
import { LinearPersonPicker } from './LinearPersonPicker';
import { PanelMessage } from './PanelMessage';
import { TicketDetails } from './TicketDetails';
import { StateIcon } from './TicketMarks';
import { TicketRow } from './TicketRow';
import { useTicketView } from './useTicketView';
import { Fold } from '@/components/Fold';
import { useContentEntrance } from '@/lib/useContentEntrance';

type Tab = 'mine' | 'free';

const PLACEHOLDER_ROWS = ['w-[62%]', 'w-[48%]', 'w-[71%]', 'w-[39%]', 'w-[55%]'];

/** How long the pointer rests on a ticket before Yak reads its text ahead. */
const READ_AHEAD_MS = 150;

const optionsOf = <T extends string>(labels: Record<T, string>) => (Object.keys(labels) as T[]).map((key) => ({ key, label: labels[key] }));

const PICK = 'inline-flex h-[30px] items-center gap-1.5 whitespace-nowrap rounded-lg text-[12.5px] font-medium';

function PlaceholderRows() {
    return (
        <div role="status" aria-label="Looking for your Linear tickets" data-testid="linear-tickets-loading">
            {PLACEHOLDER_ROWS.map((width, index) => (
                <div key={width} className="flex h-[59px] items-center gap-[11px] border-b border-hair px-3.5" style={{ '--row-delay': `${index * 130}ms` } as CSSProperties}>
                    <span className="pull-request-placeholder size-[9px] rounded-full" />
                    <span className="grid flex-1 gap-[9px]">
                        <span className={cn('pull-request-placeholder h-2.5 rounded-[5px]', width)} />
                        <span className="pull-request-placeholder h-2 w-1/3 rounded-[5px] opacity-70" />
                    </span>
                    <span className="pull-request-placeholder h-8 w-[58px] rounded-lg opacity-60" />
                </div>
            ))}
        </div>
    );
}

/** The line above a group. A group of work that is under way or done folds away under it. */
function GroupLine({ group, isShut, isSticky, onToggle }: { group: TicketGroup; isShut: boolean; isSticky: boolean; onToggle: () => void }) {
    const tint = group.state?.stateColor ?? (group.hasThreads ? 'var(--accent)' : 'var(--idle)');

    return (
        <h3 className={cn(isSticky && 'sticky top-0 z-[2]')}>
            <button
                type="button"
                aria-expanded={!isShut}
                onClick={onToggle}
                className="flex h-[34px] w-full cursor-pointer items-center gap-2 border-b border-hair bg-[color-mix(in_srgb,var(--group-tint)_9%,var(--tickets-surface))] px-3.5 text-left text-[12.5px] font-semibold text-body hover:bg-[color-mix(in_srgb,var(--group-tint)_15%,var(--tickets-surface))] max-sm:h-11"
                style={{ '--group-tint': tint } as CSSProperties}
            >
                {group.state !== null && <StateIcon state={group.state} isNamed={false} />}
                {group.hasThreads && <MessageSquare size={14} className="shrink-0 text-accent-text" aria-hidden="true" />}
                <span className="min-w-0 truncate">{group.title}</span>
                <span className="font-medium tabular-nums text-muted">{group.tickets.length}</span>
                <span className="ml-auto shrink-0 font-normal text-muted">{group.note ?? (group.state?.stateType === 'unstarted' ? 'Ready to start' : null)}</span>
                <ChevronDown size={14} className={cn('shrink-0 text-muted transition-transform motion-reduce:transition-none', isShut && '-rotate-90')} aria-hidden="true" />
            </button>
        </h3>
    );
}

/**
 * The viewer's Linear tickets beside the start screen, or under its composer where there is no room: their threads, what
 * they can start, and folded under that what is under way without Yak. The page brings the list a job read last time, and
 * reloads the prop when the job has read it again.
 *
 * An open ticket needs more width than the list, so the panel grows for it. In a small window it covers the composer.
 *
 * As a `drawer` it floats over any other page, which does not have the prop, so the drawer reads the list itself.
 */
export function LinearTicketsPanel({ data, isDocked, isCovering, pickedIdentifier, onPick, drawer }: { data: LinearTicketsData; isDocked: boolean; isCovering: boolean; pickedIdentifier: string | null; onPick: (ticket: LinearTicket) => void; drawer?: { onClose: () => void; onReload: () => void } }) {
    const { fetched } = data;
    const list = fetched.data;
    const userId = usePage<PageProps>().props.auth.user?.id;
    const [tab, setTab] = useState<Tab>('mine');
    const [pickedScope, setScope] = useState<TicketScope>('cycle');
    const [openIdentifier, setOpenIdentifier] = useState<string | null>(null);
    const [isPickingPerson, setIsPickingPerson] = useState(false);
    const [isRetrying, setIsRetrying] = useState(false);
    const { view, change, toggleGroup } = useTicketView(data.arrangement);
    const listRef = useRef<HTMLDivElement>(null);
    /** Where the person was in the list when they opened a ticket. */
    const leftAt = useRef<{ top: number; identifier: string } | null>(null);
    const readAhead = useRef<{ timer?: ReturnType<typeof setTimeout>; done: Set<string> }>({ done: new Set() });

    useLiveProps({ channel: userId === undefined ? null : `user.${userId}`, props: ['linearTickets'], isWaiting: fetched.state !== 'ready' || isRetrying, isNamedOnly: drawer !== undefined, onReload: drawer?.onReload });

    const retry = () => {
        setIsRetrying(true);
        void fetch(linearTicketsRoute.url({ query: { retry: 1 } }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .catch(() => undefined)
            .then(() => {
                if (drawer === undefined) {
                    router.reload({ only: ['linearTickets'], onFinish: () => setIsRetrying(false) });
                } else {
                    setIsRetrying(false);
                    drawer.onReload();
                }
            });
    };

    const allTeams = list?.teams ?? [];
    // A team can leave the list with the next read. A filter on it would hide every ticket, so it counts for nothing then.
    const pickedTeams = view.filters.teams.filter((key) => allTeams.some((entry) => entry.key === key));
    const filters = list === null ? view.filters : { ...view.filters, teams: pickedTeams };
    const isFiltered = filterNames(filters, allTeams).length > 0;
    const team = pickedTeams.length === 1 ? pickedTeams[0] : null;
    const teams = list === null ? [] : teamsOf(list, team);
    const shownTeams = pickedTeams.length === 0 ? allTeams : allTeams.filter((entry) => pickedTeams.includes(entry.key));
    const scope = scopeOf(pickedScope, teams);
    const choices = scopeChoices(teams);
    const isOwnTab = tab === 'mine';
    const everything = list === null ? [] : ticketsIn(list, scope, team);
    const tabTickets = everything.filter((ticket) => ticket.isMine === isOwnTab);
    const tickets = narrowTickets(everything, filters);
    const own = tickets.filter((ticket) => ticket.isMine);
    const free = tickets.filter((ticket) => !ticket.isMine);
    const ownDoneCount = own.filter(isDone).length;
    const looseCount = free.filter(isReadyToStart).length;
    const groups = ticketGroups(isOwnTab ? own : free, view, allTeams, isOwnTab);
    const isListed = list !== null && list.person !== null;
    const openTicket = list?.tickets.find((ticket) => ticket.identifier === openIdentifier) ?? null;
    const isTicketDocked = openTicket !== null && isDocked;
    const refreshingSince = fetched.state === 'refreshing' || isRetrying ? fetched.updatedAt : null;
    const entrance = useContentEntrance(list === null && (fetched.state !== 'unreachable' || isRetrying));

    const open = (identifier: string): boolean => {
        const isOnList = list?.tickets.some((ticket) => ticket.identifier === identifier) === true;

        if (isOnList) {
            if (openTicket === null) {
                leftAt.current = { top: listRef.current?.scrollTop ?? 0, identifier };
            }
            setOpenIdentifier(identifier);
        }

        return isOnList;
    };
    const pick = (ticket: LinearTicket) => {
        // The composer takes the focus.
        leftAt.current = null;
        setOpenIdentifier(null);
        onPick(ticket);
    };
    /** The first read of a ticket takes a job a moment, so it starts when the pointer rests on the row. */
    const hover = (identifier: string) => {
        const { timer, done } = readAhead.current;
        clearTimeout(timer);
        readAhead.current.timer = setTimeout(() => {
            if (!done.has(identifier)) {
                done.add(identifier);
                void fetch(showTicket.url(identifier), { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).catch(() => undefined);
            }
        }, READ_AHEAD_MS);
    };

    useLayoutEffect(() => () => clearTimeout(readAhead.current.timer), []);

    // Back from a ticket, the list stands where it was, and so does the focus.
    useLayoutEffect(() => {
        const place = leftAt.current;

        if (!isTicketDocked && place !== null && listRef.current !== null) {
            leftAt.current = null;
            listRef.current.scrollTop = place.top;
            listRef.current.querySelector<HTMLElement>(`[data-testid="linear-ticket-${place.identifier}"] button`)?.focus({ preventScroll: true });
        }
    }, [isTicketDocked]);

    const rows = (part: TicketPart) => (
        <ul>
            {nested(part.tickets).map(({ ticket, isChild }) => (
                <TicketRow key={ticket.id} ticket={ticket} details={view.details} isChild={isChild} isPicked={ticket.identifier === pickedIdentifier} onOpen={() => open(ticket.identifier)} onStart={() => pick(ticket)} onHover={() => hover(ticket.identifier)} />
            ))}
        </ul>
    );
    const sectionOf = (group: TicketGroup) => {
        const isShut = view.group !== null && isFolded(group, view.collapsed);

        return (
            <section key={group.key} aria-label={group.title} className="border-b border-hair last:border-b-0" data-testid={`linear-group-${group.key}`}>
                {view.group !== null && <GroupLine group={group} isShut={isShut} isSticky={isDocked} onToggle={() => toggleGroup(group.key)} />}
                <Fold isOpen={!isShut}>
                    {!isShut && (group.parts === null ? rows(group) : group.parts.map((part) => (
                        <div key={part.key} className="border-b border-hair last:border-b-0">
                            <h4 className="flex items-center gap-2 border-b border-hair px-3.5 py-1.5 text-[12px] text-muted">
                                <span className="min-w-0 truncate font-medium text-body">{part.title}</span> <span className="tabular-nums">{part.tickets.length}</span>
                                {part.note !== null && <span className="ml-auto shrink-0">{part.note}</span>}
                            </h4>
                            {rows(part)}
                        </div>
                    )))}
                </Fold>
            </section>
        );
    };
    const nextCycleButton = scope === 'cycle' && choices.includes('next') ? <Button variant="secondary" onClick={() => setScope('next')}>Look at next cycle</Button> : undefined;
    const freeButton = looseCount > 0 ? <Button variant="secondary" onClick={() => setTab('free')}>See {looseCount} unassigned</Button> : nextCycleButton;
    const where = scope === 'cycle' ? ' this cycle' : scope === 'next' ? ' in the next cycle' : '';

    const allSections: MenuSection[] = [
        { key: 'scope', picks: 'one', entries: choices.map((choice) => ({ kind: 'choice', key: choice, label: SCOPE_LABELS[choice], note: cycleNames(choice, teams), isPicked: choice === scope, onSelect: () => setScope(choice), closes: true, testId: `linear-scope-${choice}` })) },
        {
            key: 'arrange',
            entries: [
                filterSubmenu({
                    fields: FILTER_FIELDS.map(({ key, label }) => filterField({ key, label, options: filterOptions(key === 'teams' && list !== null ? ticketsIn(list, scope, null).filter((ticket) => ticket.isMine === isOwnTab) : tabTickets, filters, key, allTeams), picked: filters[key], onChange: (next) => change({ filters: { ...filters, [key]: next } }) })),
                    switches: [{ kind: 'choice', key: 'thread', label: 'Has a thread', count: threadCount(tabTickets, filters), isPicked: filters.hasThread, onSelect: () => change({ filters: { ...filters, hasThread: !filters.hasThread } }), testId: 'filter-thread' }],
                    active: filterNames(filters, allTeams),
                    onClear: () => change({ filters: NO_FILTERS }),
                }),
                groupSubmenu({ options: optionsOf(GROUPING_LABELS), group: view.group, subgroup: view.subgroup, onChange: change }),
                sortSubmenu({ options: optionsOf(ORDER_LABELS), picked: view.order, onChange: (order) => change({ order: order as TicketOrder }) }),
                detailsSubmenu({ label: 'Row details', options: optionsOf(DETAIL_LABELS), shown: view.details, onChange: (details) => change({ details }) }),
            ],
        },
    ];
    // A team without cycles has no scope to pick.
    const sections = allSections.filter((section) => section.entries.length > 0);

    const content = (): ReactNode => {
        if (data.connection !== 'connected') {
            const isExpired = data.connection === 'expired';

            return (
                <PanelMessage icon={Unplug} title={isExpired ? 'Yak is signed out of Linear' : 'See your Linear tickets here'} testId={`linear-${data.connection}`} action={data.canConnect && <a href={connectLinear.url()}><Button variant={isExpired ? 'primary' : 'secondary'} tabIndex={-1}>{isExpired ? 'Connect again' : 'Connect Linear'}</Button></a>}>
                    {isExpired ? `${data.canConnect ? 'Connect again to see your tickets.' : 'Ask an admin to connect it again.'} Threads that you already have go on.` : 'Connect Linear, and everybody on the team can start a thread from a ticket.'}
                </PanelMessage>
            );
        }

        if (list === null) {
            return fetched.state === 'unreachable' && !isRetrying
                ? <PanelMessage icon={Unplug} title="Linear did not answer" testId="linear-tickets-failed" isAlert action={<Button variant="secondary" onClick={retry}>Try again</Button>}>Your tickets are not here yet. You can still start a new thread.</PanelMessage>
                : <PlaceholderRows />;
        }

        if (list.person === null) {
            return <PanelMessage icon={UserSearch} title="Yak does not know who you are in Linear" testId="linear-unknown-person" action={<Button variant="secondary" onClick={() => setIsPickingPerson(true)}>Pick yourself</Button>}>Nobody in Linear uses {data.email}. Pick yourself once, and Yak remembers it.</PanelMessage>;
        }

        if (groups.length === 0 && isFiltered && tabTickets.length > 0) {
            return <PanelMessage icon={FilterX} title="No tickets match these filters" testId="linear-none-match" action={<Button variant="secondary" onClick={() => change({ filters: NO_FILTERS })}>Clear filters</Button>} />;
        }

        if (!isOwnTab) {
            return groups.length > 0 ? groups.map(sectionOf) : <PanelMessage icon={Inbox} title="Everything has an owner" testId="linear-none-free" action={nextCycleButton}>No unassigned tickets in {team ?? 'your teams'}{where}.</PanelMessage>;
        }

        const hasOpen = own.length > ownDoneCount;
        const isReadyGroup = (group: TicketGroup) => group.hasThreads || !group.startsFolded;
        // Between what the person has and what is under way: the place where the tickets to start would stand.
        const message = isFiltered && groups.length > 0 ? null : !hasOpen && ownDoneCount > 0 ? (
            <PanelMessage icon={CircleCheck} title={scope === 'cycle' ? 'You finished this cycle' : 'All your tickets are done'} testId="linear-cycle-done" action={freeButton}>{ownDoneCount === 1 ? 'Your only ticket is done.' : `All ${ownDoneCount} of your tickets are done.`}</PanelMessage>
        ) : !hasOpen ? (
            <PanelMessage icon={Inbox} title={`Nothing is assigned to you${where}`} testId="linear-none-mine" action={freeButton}>{looseCount === 0 ? 'You can still start a new thread.' : looseCount === 1 ? 'One ticket in your teams has no owner yet.' : `${looseCount} tickets in your teams have no owner yet.`}</PanelMessage>
        ) : view.group === 'status' && !own.some(isReadyToStart) ? (
            <div className="border-b border-hair"><PanelMessage icon={CircleCheck} title="Nothing left to start" testId="linear-none-ready" action={freeButton}>Somebody works on all your tickets already.</PanelMessage></div>
        ) : null;

        return (
            <>
                {groups.filter(isReadyGroup).map(sectionOf)}
                {message}
                {groups.filter((group) => !isReadyGroup(group)).map(sectionOf)}
            </>
        );
    };

    const teamLabel = pickedTeams.length === 0 ? 'All my teams' : pickedTeams.length === 1 ? pickedTeams[0] : `${pickedTeams.length} teams`;
    const line = cycleLine(scope, teams);
    // The open tickets of a team without cycles are no part of what is left in this one.
    const inCycle = own.filter((ticket) => ticket.cycle === 'active');
    const doneInCycle = inCycle.filter(isDone).length;
    const hasProgress = isOwnTab && scope === 'cycle' && inCycle.length > 0;
    const frame = cn(
        // A click on plain text focuses the panel itself, so Escape still reaches it.
        'flex flex-col bg-[var(--tickets-surface)] text-[13px] outline-none',
        // Beside the page it is a sidebar like the one on the left. Under the composer it is a card.
        isDocked ? '[--tickets-surface:var(--sidebar)]' : '[--tickets-surface:var(--panel)]',
        !isDocked ? 'mt-6 w-full overflow-hidden rounded-xl border border-hair' : isTicketDocked && isCovering ? 'absolute inset-0 z-10' : cn('shrink-0 border-hair transition-[width] duration-200 ease-out motion-reduce:transition-none', isTicketDocked ? 'w-[clamp(560px,calc(100%-360px),920px)]' : 'w-[clamp(350px,36%,400px)]', drawer === undefined ? 'border-l' : 'max-w-full overflow-hidden rounded-xl border shadow-overlay'),
    );

    const closePersonPicker = () => {
        setIsPickingPerson(false);
        drawer?.onReload();
    };

    if (isPickingPerson) {
        return <aside tabIndex={-1} className={cn(frame, !isDocked && 'max-h-[70svh]')} aria-label="Your Linear tickets"><LinearPersonPicker onClose={closePersonPicker} /></aside>;
    }

    const details = () => {
        if (openTicket === null) {
            return null;
        }
        const shown = shownTickets(groups, view.group === null ? [] : view.collapsed).map((ticket) => ticket.identifier);
        const index = shown.indexOf(openTicket.identifier);

        return <TicketDetails ticket={openTicket} person={list?.person ?? ''} movesTickets={data.movesTickets} place={index === -1 ? null : { index, count: shown.length, previous: shown[index - 1] ?? null, next: shown[index + 1] ?? null }} onStart={() => pick(openTicket)} onBack={() => setOpenIdentifier(null)} onOpen={open} />;
    };

    const backOnEscape = (event: KeyboardEvent) => {
        if (event.key === 'Escape' && !event.defaultPrevented) {
            // The drawer around it would close on the same key.
            event.preventDefault();
            setOpenIdentifier(null);
        }
    };

    if (isTicketDocked) {
        return <aside tabIndex={-1} className={frame} aria-label="Your Linear tickets" onKeyDown={backOnEscape}>{details()}</aside>;
    }

    return (
        <aside tabIndex={-1} id="linear-tickets" className={cn(frame, !isDocked && 'scroll-mt-3')} aria-label="Your Linear tickets" data-testid="linear-tickets">
            <div className={cn('px-3.5 pb-3 pt-3', data.connection === 'connected' && 'border-b border-hair')}>
                <div className="flex min-h-[30px] items-center gap-2">
                    {isListed ? (
                        <ViewMenu title="Your Linear tickets" sections={sections} filters={filterNames(filters, allTeams)} onClearFilters={() => change({ filters: NO_FILTERS })} testId="linear-view" className="-ml-2 flex-1" />
                    ) : (
                        <h2 className="flex-1 text-[14px] font-semibold text-body">Your Linear tickets</h2>
                    )}
                    {isListed && <a href={`https://linear.app/${list.urlKey}`} target="_blank" rel="noreferrer" className={cn(PICK, 'shrink-0 px-1.5 text-muted hover:text-body max-sm:h-10')}>Open Linear <ExternalLink size={12} aria-hidden="true" /></a>}
                    {drawer !== undefined && <button type="button" onClick={drawer.onClose} aria-label="Close your Linear tickets" className="inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body"><X size={16} aria-hidden="true" /></button>}
                </div>
                {isListed && (
                    <div className="mt-2.5 flex gap-0.5 rounded-[10px] border border-hair bg-panel-2 p-0.5" role="group" aria-label="Whose tickets">
                        {([['mine', 'Assigned to you', own.length - ownDoneCount], ['free', 'Unassigned', free.length]] as const).map(([key, label, count]) => (
                            <button key={key} type="button" aria-pressed={tab === key} onClick={() => setTab(key)} className={cn('inline-flex h-[30px] flex-1 cursor-pointer items-center justify-center gap-1.5 rounded-lg text-[13px] font-medium max-sm:h-9', tab === key ? 'bg-panel text-body shadow-[0_1px_2px_rgba(0,0,0,0.1),0_0_0_1px_var(--border)]' : 'text-muted hover:text-body')} data-testid={`linear-tab-${key}`}>
                                {label} <span className="text-[11.5px] tabular-nums text-muted">{count}</span>
                            </button>
                        ))}
                    </div>
                )}
            </div>
            {isListed && (
                <>
                    <div className="flex items-center gap-2.5 py-1.5 pl-3.5 pr-2 text-[12.5px] max-sm:gap-1.5 text-muted" data-testid="linear-cycle">
                        {/* The date takes only the room that is left, so the name is cut last. */}
                        <span className="truncate font-medium text-body">{line.label}</span>
                        {line.date !== null && <span className="min-w-0 max-w-max flex-1 truncate">{line.date}</span>}
                        {hasProgress && <span className="shrink-0">{doneInCycle} of {inCycle.length} done</span>}
                        {list.teams.length > 1 && (
                            <span className="ml-auto shrink-0">
                                <Menu
                                    aria-label={`Linear team: ${teamLabel === 'All my teams' ? 'all my teams' : teamLabel}`}
                                    trigger={<span className={cn(PICK, 'px-1.5 text-muted')}>{teamLabel} <ChevronDown size={13} aria-hidden="true" /></span>}
                                    items={[{ key: 'all', label: 'All my teams', checked: pickedTeams.length === 0, onSelect: () => change({ filters: { ...filters, teams: [] } }) }, ...list.teams.map(({ key, name }) => ({ key: `team-${key}`, label: name, checked: pickedTeams.includes(key), onSelect: () => change({ filters: { ...filters, teams: [key] } }) }))]}
                                />
                            </span>
                        )}
                    </div>
                    <div className="h-[3px] shrink-0 bg-panel-2" aria-hidden="true">{hasProgress && <div className="h-full bg-merged" style={{ width: `${(doneInCycle / inCycle.length) * 100}%` }} />}</div>
                </>
            )}
            {fetched.state === 'unreachable' && list !== null && !isRetrying && (
                <div role="status" className="flex items-center gap-2 border-b border-hair bg-warn-soft px-3.5 py-2 text-[12.5px] text-warn" data-testid="linear-tickets-stale">
                    <WifiOff size={13} className="shrink-0" aria-hidden="true" />
                    <span className="min-w-0 flex-1">Could not reach Linear.{fetched.updatedAt !== null && ` List from ${formatAgo(fetched.updatedAt)}.`}</span>
                    <Button onClick={retry}>Retry</Button>
                </div>
            )}
            <div ref={listRef} className={cn('min-h-0', isDocked && 'flex-1 overflow-y-auto', entrance)} data-testid="linear-list">
                {content()}
                {isListed && isCutOff({ cutOff: list.cutOff, teams: shownTeams }, scope, isOwnTab) && <p className="border-t border-hair px-3.5 py-2.5 text-[12px] text-muted" data-testid="linear-cut-off">Yak could not load every ticket, so this list has only the ones that changed last. Open Linear to see the others.</p>}
            </div>
            {isListed && (refreshingSince !== null || data.isPersonPicked) && (
                <div className="flex items-center gap-2 border-t border-hair px-3.5 py-2.5 text-[12px] text-muted" data-testid="linear-bottom">
                    {refreshingSince !== null && (
                        <span role="status" className="inline-flex items-center gap-1.5" data-testid="linear-tickets-refreshing"><RefreshCw size={12} className="animate-spin motion-reduce:animate-none" aria-hidden="true" /> {formatAgo(refreshingSince)}</span>
                    )}
                    {data.isPersonPicked && <button type="button" onClick={() => setIsPickingPerson(true)} className="ml-auto min-w-0 cursor-pointer truncate underline underline-offset-2 hover:text-body">Not {list.person}?</button>}
                </div>
            )}
            {!isDocked && (
                <Sheet open={openTicket !== null} onOpenChange={(isOpen) => !isOpen && setOpenIdentifier(null)} side="bottom" title={openTicket?.identifier ?? 'Ticket'} hideTitle className="max-h-[85dvh] rounded-t-[18px] p-0">
                    {details()}
                </Sheet>
            )}
        </aside>
    );
}
