import { router, usePage } from '@inertiajs/react';
import { Button, Menu, Sheet, cn } from '@geocodio/console-ui';
import { ChevronDown, CircleCheck, ExternalLink, Inbox, RefreshCw, Unplug, UserSearch, WifiOff } from 'lucide-react';
import { useState, type CSSProperties, type ReactNode } from 'react';
import { useLiveProps } from '@/components/async/useLiveProps';
import { formatAgo } from '@/lib/format';
import { SCOPE_LABELS, countOf, cycleLine, freeGroups, ownGroups, scopeChoices, scopeOf, teamsOf, ticketsIn, type TicketGroup, type TicketScope } from '@/lib/linearTickets';
import { redirect as connectLinear } from '@/routes/auth/linear';
import { linearTickets as linearTicketsRoute } from '@/routes/threads';
import type { LinearTicket, LinearTicketsData } from '@/types/linear';
import type { PageProps } from '@/types/shared';
import { LinearPersonPicker } from './LinearPersonPicker';
import { PanelMessage } from './PanelMessage';
import { TicketDetails } from './TicketDetails';
import { TicketRow } from './TicketRow';

type Tab = 'mine' | 'free';

const PLACEHOLDER_ROWS = ['w-[62%]', 'w-[48%]', 'w-[71%]', 'w-[39%]', 'w-[55%]'];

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

/**
 * The viewer's Linear tickets beside the start screen, or under its composer where there is no room: what waits for
 * them, what is left in the cycle, and what nobody has yet. The page brings the list a job read last time, and reloads
 * the prop when the job has read it again.
 */
export function LinearTicketsPanel({ data, isDocked, pickedIdentifier, onPick }: { data: LinearTicketsData; isDocked: boolean; pickedIdentifier: string | null; onPick: (ticket: LinearTicket) => void }) {
    const { fetched } = data;
    const list = fetched.data;
    const userId = usePage<PageProps>().props.auth.user?.id;
    const [tab, setTab] = useState<Tab>('mine');
    const [pickedScope, setScope] = useState<TicketScope>('cycle');
    const [pickedTeam, setTeam] = useState<string | null>(null);
    const [isDoneShown, setIsDoneShown] = useState(false);
    const [openIdentifier, setOpenIdentifier] = useState<string | null>(null);
    const [isPickingPerson, setIsPickingPerson] = useState(false);
    const [isRetrying, setIsRetrying] = useState(false);

    useLiveProps({ channel: userId === undefined ? null : `user.${userId}`, props: ['linearTickets'], isWaiting: fetched.state !== 'ready' || isRetrying });

    const retry = () => {
        setIsRetrying(true);
        void fetch(linearTicketsRoute.url({ query: { retry: 1 } }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .catch(() => undefined)
            .then(() => router.reload({ only: ['linearTickets'], onFinish: () => setIsRetrying(false) }));
    };

    // A team can leave the list with the next read.
    const team = list?.teams.some(({ key }) => key === pickedTeam) ? pickedTeam : null;
    const teams = list === null ? [] : teamsOf(list, team);
    const scope = scopeOf(pickedScope, teams);
    const choices = scopeChoices(teams);
    const tickets = list === null ? [] : ticketsIn(list, scope, team);
    const own = ownGroups(tickets);
    const free = freeGroups(tickets);
    const ownCount = countOf(own.groups);
    const freeCount = countOf(free);
    const looseCount = countOf(free.filter((group) => group.key === 'loose'));
    const isListed = list !== null && list.person !== null;
    const openTicket = list?.tickets.find((ticket) => ticket.identifier === openIdentifier) ?? null;

    const pick = (ticket: LinearTicket) => {
        setOpenIdentifier(null);
        onPick(ticket);
    };
    const rows = (group: TicketGroup) => (
        <ul key={`${group.key}-rows`}>
            {group.tickets.map((ticket) => <TicketRow key={ticket.id} ticket={ticket} isPicked={ticket.identifier === pickedIdentifier} onOpen={() => setOpenIdentifier(ticket.identifier)} onStart={() => pick(ticket)} />)}
        </ul>
    );
    const groupsOf = (groups: TicketGroup[]) => <div>{groups.map((group) => (
        <section key={group.key} aria-label={group.label ?? undefined} className="border-b border-hair last:border-b-0" data-testid={`linear-group-${group.key}`}>
            {group.label !== null && (
                <h3 className={cn('flex items-center gap-1.5 border-b border-hair bg-panel-2 px-3.5 py-1.5 text-[12px] font-semibold text-muted', isDocked && 'sticky top-0 z-[1]')}>
                    {group.label} <span className="font-medium tabular-nums">{group.tickets.length}</span>
                </h3>
            )}
            {rows(group)}
        </section>
    ))}</div>;
    const nextCycleButton = scope === 'cycle' && choices.includes('next') ? <Button variant="secondary" onClick={() => setScope('next')}>Look at next cycle</Button> : undefined;
    const freeButton = looseCount > 0 ? <Button variant="secondary" onClick={() => setTab('free')}>See {looseCount} unassigned</Button> : nextCycleButton;
    const where = scope === 'cycle' ? ' this cycle' : scope === 'next' ? ' in the next cycle' : '';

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

        if (tab === 'free') {
            return freeCount > 0 ? groupsOf(free) : <PanelMessage icon={Inbox} title="Everything has an owner" testId="linear-none-free" action={nextCycleButton}>No unassigned tickets in {team ?? 'your teams'}{where}.</PanelMessage>;
        }

        return (
            <>
                {ownCount > 0 ? groupsOf(own.groups) : own.done.length > 0 ? (
                    <PanelMessage icon={CircleCheck} title="You finished this cycle" testId="linear-cycle-done" action={freeButton}>{own.done.length === 1 ? 'Your only ticket is done.' : `All ${own.done.length} of your tickets are done.`}</PanelMessage>
                ) : (
                    <PanelMessage icon={Inbox} title={`Nothing is assigned to you${where}`} testId="linear-none-mine" action={freeButton}>{looseCount === 0 ? 'You can still start a new thread.' : looseCount === 1 ? 'One ticket in your teams has no owner yet.' : `${looseCount} tickets in your teams have no owner yet.`}</PanelMessage>
                )}
                {own.done.length > 0 && (
                    <>
                        <button type="button" aria-expanded={isDoneShown} onClick={() => setIsDoneShown(!isDoneShown)} className="flex h-[38px] w-full cursor-pointer items-center justify-center border-t border-hair text-[13px] font-medium text-muted hover:bg-panel-2 hover:text-body">{isDoneShown ? 'Hide' : 'Show'} {own.done.length} done</button>
                        {isDoneShown && <div className="border-t border-hair">{rows({ key: 'todo', label: null, tickets: own.done })}</div>}
                    </>
                )}
            </>
        );
    };

    const line = cycleLine(scope, teams);
    // The open tickets of a team without cycles are no part of what is left in this one.
    const total = tickets.filter((ticket) => ticket.isMine && ticket.cycle === 'active').length;
    const hasProgress = tab === 'mine' && scope === 'cycle' && total > 0;
    const frame = cn('flex flex-col bg-panel text-[13px]', isDocked ? 'w-[clamp(350px,36%,400px)] shrink-0 border-l border-hair' : 'mt-6 w-full overflow-hidden rounded-xl border border-hair');

    if (isPickingPerson) {
        return <aside className={cn(frame, !isDocked && 'max-h-[70svh]')} aria-label="Your Linear tickets"><LinearPersonPicker onClose={() => setIsPickingPerson(false)} /></aside>;
    }

    if (openTicket !== null && isDocked) {
        return <aside className={frame} aria-label="Your Linear tickets"><TicketDetails key={openTicket.id} ticket={openTicket} movesTickets={data.movesTickets} onStart={() => pick(openTicket)} onBack={() => setOpenIdentifier(null)} /></aside>;
    }

    return (
        <aside className={frame} aria-label="Your Linear tickets" data-testid="linear-tickets">
            <div className={cn('px-3.5 pb-3 pt-3', data.connection === 'connected' && 'border-b border-hair')}>
                <div className="flex min-h-[30px] items-center gap-2">
                    <h2 className="flex-1 text-[14px] font-semibold text-body">Your Linear tickets</h2>
                    {isListed && choices.length > 0 && (
                        <Menu
                            aria-label={`Which tickets to show: ${SCOPE_LABELS[scope]}`}
                            trigger={<span className={cn(PICK, 'border border-hair bg-panel pl-2.5 pr-2 text-body')} data-testid="linear-scope">{SCOPE_LABELS[scope]} <ChevronDown size={13} className="text-faint" aria-hidden="true" /></span>}
                            items={choices.map((choice) => ({ key: choice, label: SCOPE_LABELS[choice], checked: choice === scope, onSelect: () => setScope(choice) }))}
                        />
                    )}
                </div>
                {isListed && (
                    <div className="mt-2.5 flex gap-0.5 rounded-[10px] border border-hair bg-panel-2 p-0.5" role="group" aria-label="Whose tickets">
                        {([['mine', 'Assigned to you', ownCount], ['free', 'Unassigned', freeCount]] as const).map(([key, label, count]) => (
                            <button key={key} type="button" aria-pressed={tab === key} onClick={() => setTab(key)} className={cn('inline-flex h-[30px] flex-1 cursor-pointer items-center justify-center gap-1.5 rounded-lg text-[13px] font-medium max-sm:h-9', tab === key ? 'bg-panel text-body shadow-[0_1px_2px_rgba(0,0,0,0.1),0_0_0_1px_var(--border)]' : 'text-muted hover:text-body')} data-testid={`linear-tab-${key}`}>
                                {label} <span className="text-[11.5px] tabular-nums text-muted">{count}</span>
                            </button>
                        ))}
                    </div>
                )}
            </div>
            {isListed && (
                <>
                    <div className="flex items-center gap-2.5 py-1.5 pl-3.5 pr-2 text-[12.5px] text-muted" data-testid="linear-cycle">
                        <span className="truncate font-medium text-body">{line.label}</span>
                        {line.date !== null && <span className="shrink-0">{line.date}</span>}
                        {hasProgress && <span className="shrink-0">{own.done.length} of {total} done</span>}
                        {list.teams.length > 1 && (
                            <span className="ml-auto shrink-0">
                                <Menu
                                    aria-label={`Linear team: ${team ?? 'all my teams'}`}
                                    trigger={<span className={cn(PICK, 'px-1.5 text-muted')}>{team ?? 'All my teams'} <ChevronDown size={13} aria-hidden="true" /></span>}
                                    items={[{ key: 'all', label: 'All my teams', checked: team === null, onSelect: () => setTeam(null) }, ...list.teams.map(({ key, name }) => ({ key: `team-${key}`, label: name, checked: team === key, onSelect: () => setTeam(key) }))]}
                                />
                            </span>
                        )}
                    </div>
                    <div className="h-[3px] shrink-0 bg-panel-2" aria-hidden="true">{hasProgress && <div className="h-full bg-merged" style={{ width: `${(own.done.length / total) * 100}%` }} />}</div>
                </>
            )}
            {fetched.state === 'unreachable' && list !== null && !isRetrying && (
                <div role="status" className="flex items-center gap-2 border-b border-hair bg-warn-soft px-3.5 py-2 text-[12.5px] text-warn" data-testid="linear-tickets-stale">
                    <WifiOff size={13} className="shrink-0" aria-hidden="true" />
                    <span className="min-w-0 flex-1">Could not reach Linear.{fetched.updatedAt !== null && ` List from ${formatAgo(fetched.updatedAt)}.`}</span>
                    <Button onClick={retry}>Retry</Button>
                </div>
            )}
            <div className={cn('min-h-0', isDocked && 'flex-1 overflow-y-auto')} data-testid="linear-list">
                {content()}
                {isListed && list.hasMore && <p className="border-t border-hair px-3.5 py-2.5 text-[12px] text-muted">There are more tickets than Yak lists here. Linear has them all.</p>}
            </div>
            {isListed && (
                <div className="flex items-center gap-2 border-t border-hair px-3.5 py-2.5 text-[12px] text-muted">
                    <a href={`https://linear.app/${list.urlKey}`} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 underline underline-offset-2 hover:text-body">Open Linear <ExternalLink size={12} aria-hidden="true" /></a>
                    {(fetched.state === 'refreshing' || isRetrying) && fetched.updatedAt !== null && (
                        <span role="status" className="inline-flex items-center gap-1.5" data-testid="linear-tickets-refreshing"><RefreshCw size={12} className="animate-spin motion-reduce:animate-none" aria-hidden="true" /> {formatAgo(fetched.updatedAt)}</span>
                    )}
                    {data.isPersonPicked && <button type="button" onClick={() => setIsPickingPerson(true)} className="ml-auto min-w-0 cursor-pointer truncate underline underline-offset-2 hover:text-body">Not {list.person}?</button>}
                </div>
            )}
            {!isDocked && (
                <Sheet open={openTicket !== null} onOpenChange={(isOpen) => !isOpen && setOpenIdentifier(null)} side="bottom" title={openTicket?.identifier ?? 'Ticket'} hideTitle className="max-h-[85dvh] rounded-t-[18px] p-0">
                    {openTicket !== null && <TicketDetails key={openTicket.id} ticket={openTicket} movesTickets={data.movesTickets} onStart={() => pick(openTicket)} onBack={() => setOpenIdentifier(null)} />}
                </Sheet>
            )}
        </aside>
    );
}
