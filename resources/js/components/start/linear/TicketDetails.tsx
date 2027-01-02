import { Link } from '@inertiajs/react';
import { Button, Menu, Skeleton, cn } from '@geocodio/console-ui';
import { ArrowLeft, Box, ChevronDown, ChevronUp, CirclePlay, CircleUserRound, Ellipsis, ExternalLink, FileX2, Unplug } from 'lucide-react';
import type { ReactNode } from 'react';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { useLinearAnswer } from '@/components/threads/linear/useLinearAnswer';
import { formatAgoLong } from '@/lib/format';
import { isDone, isReadyToStart, priorityLabel, startEffect, underWayLine } from '@/lib/linearTickets';
import { show as showThread } from '@/routes/threads';
import { show } from '@/routes/threads/linear-tickets';
import type { LinearTicket, LinearTicketText, RelatedTicket } from '@/types/linear';
import { PanelMessage } from './PanelMessage';
import { LabelPill, PointsIcon, PriorityIcon, StateIcon, pointsLabel, pullRequestLook } from './TicketMarks';
import { TicketText } from './TicketText';
import { useContentEntrance } from '@/lib/useContentEntrance';

const ICON_BUTTON = 'inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body disabled:cursor-default disabled:opacity-35 disabled:hover:bg-transparent max-sm:size-11';
const RELATIONS = [['blockedBy', 'Blocked by'], ['blocking', 'Blocking'], ['related', 'Related']] as const;

type Props = {
    ticket: LinearTicket;
    /** Who the viewer is in Linear. */
    person: string;
    movesTickets: boolean;
    /** Where the ticket stands in the list on screen; null when it is not in it. */
    place: { index: number; count: number; previous: string | null; next: string | null } | null;
    onStart: () => void;
    onBack: () => void;
    /** Opens another ticket of the list, and says whether the list has it. */
    onOpen: (identifier: string) => boolean;
};

/** A ticket that this one names: it opens here when the list has it, and in Linear otherwise. */
function TicketLink({ ticket, onOpen, className, children }: { ticket: RelatedTicket; onOpen: Props['onOpen']; className?: string; children?: ReactNode }) {
    return (
        <a
            href={ticket.url}
            target="_blank"
            rel="noreferrer"
            onClick={(event) => !event.metaKey && !event.ctrlKey && !event.shiftKey && onOpen(ticket.identifier) && event.preventDefault()}
            className={cn('group flex min-w-0 gap-[7px] text-body [&>.linear-state]:mt-[2.5px]', className)}
        >
            <StateIcon state={ticket} />
            <span className="min-w-0">
                <span className="font-mono text-[11.5px] text-muted">{ticket.identifier}</span> <span className="group-hover:underline">{ticket.title}</span>
            </span>
            {children}
        </a>
    );
}

function Section({ title, isLate = false, children }: { title: string; /** Stands below the text where there is no column for it. */ isLate?: boolean; children: ReactNode }) {
    return (
        <section className={isLate ? 'order-4' : 'order-2'}>
            <h4 className="mb-1.5 text-[12px] font-medium text-muted">{title}</h4>
            {children}
        </section>
    );
}

function Property({ icon, children }: { icon: ReactNode; children: ReactNode }) {
    return (
        <li className="flex min-h-7 min-w-0 items-center gap-2.5">
            <span className="grid w-5 shrink-0 place-items-center text-muted">{icon}</span>
            <span className="min-w-0 truncate">{children}</span>
        </li>
    );
}

/**
 * One ticket the way Linear shows it: its text on the left and its properties on the right, or in one column where the
 * panel is narrow. The list has the title and the properties already, so only the text loads.
 */
export function TicketDetails({ ticket, person, movesTickets, place, onStart, onBack, onOpen }: Props) {
    const { answer, retry } = useLinearAnswer<LinearTicketText>(show.url(ticket.identifier));
    const text = answer?.data ?? null;
    const isGone = text === null && answer?.state === 'ready';
    const isReady = isReadyToStart(ticket);
    const note = underWayLine(ticket) ?? (isReady && !ticket.isMine ? startEffect(ticket, movesTickets) : null);
    const assignee = text !== null ? text.assigneeName : ticket.isMine ? person : null;
    const cycle = ticket.cycleSpan;
    const entrance = useContentEntrance(text === null && !isGone && answer?.state !== 'unreachable');

    const body = (): ReactNode => {
        if (text !== null) {
            return text.bodyHtml === '' ? <p className="text-[13px] text-muted">This ticket has no description.</p> : <TicketText html={text.bodyHtml} onOpen={onOpen} />;
        }
        if (answer?.state === 'unreachable') {
            return <div className="-mx-3.5"><PanelMessage icon={Unplug} title="Linear did not answer" testId="linear-ticket-failed" isAlert action={<Button variant="secondary" onClick={retry}>Try again</Button>}>The text of the ticket is not here yet.</PanelMessage></div>;
        }
        if (isGone) {
            return <div className="-mx-3.5"><PanelMessage icon={FileX2} title="This ticket is not in Linear any more" testId="linear-ticket-gone" action={<Button variant="secondary" onClick={onBack}>Back to the list</Button>}>Somebody deleted or moved it, or Yak may no longer see it.</PanelMessage></div>;
        }

        return (
            <div role="status" aria-label="Reading the ticket" className="grid gap-3">
                {['h-3.5 w-full', 'h-3.5 w-11/12', 'h-3.5 w-3/5', 'mt-2 h-40 w-full', 'mt-3 h-4 w-1/3', 'h-3.5 w-10/12'].map((shape) => <Skeleton key={shape} className={shape} />)}
            </div>
        );
    };

    return (
        <div className="dock-view-enter flex min-h-0 flex-1 flex-col" data-testid="linear-ticket-details">
            <div className="flex h-[52px] shrink-0 items-center gap-1 border-b border-hair pl-2 pr-3.5">
                <button type="button" autoFocus onClick={onBack} aria-label="Back to the list" className={ICON_BUTTON}>
                    <ArrowLeft size={16} aria-hidden="true" />
                </button>
                <span className="pl-1 font-mono text-[12px] text-body">{ticket.identifier}</span>
                {place !== null && (
                    <span className="ml-2 flex items-center text-[12px] tabular-nums text-muted max-sm:hidden" data-testid="linear-ticket-place">
                        <span className="mr-1">{place.index + 1} / {place.count}</span>
                        <button type="button" disabled={place.previous === null} onClick={() => place.previous !== null && onOpen(place.previous)} aria-label="Previous ticket" className={ICON_BUTTON}><ChevronUp size={15} aria-hidden="true" /></button>
                        <button type="button" disabled={place.next === null} onClick={() => place.next !== null && onOpen(place.next)} aria-label="Next ticket" className={ICON_BUTTON}><ChevronDown size={15} aria-hidden="true" /></button>
                    </span>
                )}
                <a href={ticket.url} target="_blank" rel="noreferrer" aria-label="Open in Linear" className="ml-auto mr-1 inline-flex h-8 shrink-0 items-center gap-1.5 rounded-control px-2 text-[13px] font-medium text-muted hover:bg-panel-2 hover:text-body">
                    <span className="max-sm:hidden">Open in Linear</span> <ExternalLink size={14} aria-hidden="true" />
                </a>
                {ticket.thread !== null ? (
                    <Link href={showThread.url(ticket.thread.id)}><Button variant="primary" tabIndex={-1}>Open thread</Button></Link>
                ) : isReady ? (
                    !isGone && <Button variant="primary" onClick={onStart}>Start thread</Button>
                ) : (
                    <>
                        {ticket.pullRequests.length === 1 && <a href={ticket.pullRequests[0].url} target="_blank" rel="noreferrer"><Button variant="secondary" tabIndex={-1}>Open pull request</Button></a>}
                        {!isDone(ticket) && !isGone && (
                            <Menu
                                aria-label="More actions"
                                trigger={<span className={ICON_BUTTON} data-testid="linear-ticket-more"><Ellipsis size={17} aria-hidden="true" /></span>}
                                items={[{ key: 'start', label: 'Start a thread anyway', onSelect: onStart }]}
                            />
                        )}
                    </>
                )}
            </div>
            {note !== null && !isGone && (
                <p className="flex shrink-0 items-center gap-2.5 border-b border-hair bg-panel-2 px-4 py-2 text-[12.5px] text-muted" data-testid="linear-ticket-note">
                    <StateIcon state={ticket} isNamed={false} /> <span className="min-w-0">{note}</span>
                </p>
            )}
            <div className="@container min-h-0 flex-1 overflow-y-auto" key={ticket.id}>
                <div className="flex flex-col gap-4 px-[18px] pb-10 pt-5 text-[13px] text-body @min-[680px]:grid @min-[680px]:grid-cols-[minmax(0,1fr)_204px] @min-[680px]:items-start @min-[680px]:gap-x-[26px] @min-[680px]:px-7 @min-[680px]:pb-12 @min-[680px]:pt-7">
                    <div className="contents @min-[680px]:block @min-[680px]:w-full @min-[680px]:max-w-[680px] @min-[680px]:justify-self-center">
                        <div>
                            <h3 className="text-[19px] font-semibold leading-[1.3] tracking-[-0.015em] text-pretty text-body @min-[680px]:text-[22px]">{ticket.title}</h3>
                            {text?.parent != null && (
                                <div className="mt-2 flex min-w-0 items-start gap-1.5 text-muted" data-testid="linear-ticket-parent">
                                    <span className="shrink-0">Sub-issue of</span>
                                    <TicketLink ticket={text.parent} onOpen={onOpen} />
                                    <span className="shrink-0 rounded-full border border-hair px-[7px] text-[11.5px] tabular-nums" title={`${text.parent.doneCount} of ${text.parent.childCount} sub-issues done`}>{text.parent.doneCount}/{text.parent.childCount}</span>
                                </div>
                            )}
                        </div>
                        <div className={cn('order-3 min-w-0 @min-[680px]:mt-5', entrance)}>
                            {body()}
                            {text !== null && text.children.length > 0 && (
                                <section className="mt-7 border-t border-hair pt-[18px]" aria-labelledby="linear-ticket-children">
                                    <h4 id="linear-ticket-children" className="mb-2 font-semibold">Sub-issues <span className="font-normal tabular-nums text-muted">{text.children.filter((child) => child.stateType === 'completed').length} of {text.children.length} done</span></h4>
                                    {text.children.map((child) => <TicketLink key={child.identifier} ticket={child} onOpen={onOpen} className="-mx-2 rounded-control px-2 py-1.5 hover:bg-panel-2" />)}
                                </section>
                            )}
                            {text !== null && text.comments.length > 0 && (
                                <section className="mt-7 border-t border-hair pt-[18px]" aria-labelledby="linear-ticket-comments">
                                    <h4 id="linear-ticket-comments" className="mb-2.5 font-semibold">Latest comments</h4>
                                    <ul className="grid gap-2.5">
                                        {text.comments.map((comment) => (
                                            <li key={`${comment.author}${comment.createdAt}`} className="rounded-card border border-hair px-3.5 py-3">
                                                <p className="mb-1.5 flex items-center gap-2"><PersonAvatar name={comment.author} size={20} /> <span className="font-medium">{comment.author}</span> <span className="text-[12px] text-muted">{formatAgoLong(comment.createdAt)}</span></p>
                                                <TicketText html={comment.html} onOpen={onOpen} className="text-[13.5px]" />
                                            </li>
                                        ))}
                                    </ul>
                                </section>
                            )}
                        </div>
                    </div>
                    <aside aria-label="Properties of the ticket" className="contents @min-[680px]:flex @min-[680px]:flex-col @min-[680px]:gap-5">
                        {ticket.pullRequests.length > 0 && (
                            <Section title={ticket.pullRequests.length === 1 ? 'Pull request' : 'Pull requests'}>
                                <ul className="grid gap-1.5">
                                    {ticket.pullRequests.map((pull) => {
                                        const { icon: Icon, tone, word } = pullRequestLook(pull);

                                        return (
                                            <li key={pull.url}>
                                                <a href={pull.url} target="_blank" rel="noreferrer" className="flex gap-2 rounded-card border border-hair px-2.5 py-2 hover:bg-panel-2">
                                                    <Icon size={14} className={cn('mt-[3px] shrink-0', tone)} aria-hidden="true" />
                                                    <span className="min-w-0"><span className="block font-medium leading-[1.4]">{pull.title || 'Pull request'}</span> <span className="text-[12px] text-muted">#{pull.number}{word !== null && ` ${word}`}</span></span>
                                                </a>
                                            </li>
                                        );
                                    })}
                                </ul>
                            </Section>
                        )}
                        <Section title="Properties">
                            <ul className="grid grid-cols-2 gap-x-3 @min-[680px]:grid-cols-1">
                                <Property icon={<StateIcon state={ticket} isNamed={false} />}>{ticket.stateName}</Property>
                                <Property icon={<PriorityIcon priority={ticket.priority} isNamed={false} />}>{priorityLabel(ticket) ?? <span className="text-muted">No priority</span>}</Property>
                                <Property icon={assignee === null ? <CircleUserRound size={16} aria-hidden="true" /> : <PersonAvatar name={assignee} size={20} />}>{assignee ?? <span className="text-muted">Unassigned</span>}</Property>
                                {ticket.estimate !== null && <Property icon={<PointsIcon />}>{pointsLabel(ticket.estimate)}</Property>}
                                {cycle !== null && <Property icon={<CirclePlay size={14} aria-hidden="true" />}>{cycle.label}</Property>}
                                {ticket.projectName !== null && <Property icon={<Box size={14} aria-hidden="true" />}>{ticket.projectName}</Property>}
                            </ul>
                        </Section>
                        {ticket.labels.length > 0 && (
                            <Section title="Labels">
                                <div className="flex flex-wrap gap-1.5">{ticket.labels.map((label) => <LabelPill key={label.name} label={label} className="h-6 px-[9px] text-[12.5px]" />)}</div>
                            </Section>
                        )}
                        {RELATIONS.map(([kind, title]) => {
                            const related = text?.relations.filter((relation) => relation.kind === kind) ?? [];

                            return related.length > 0 && (
                                <Section key={kind} title={title} isLate>
                                    <div className="grid gap-1.5">{related.map((relation) => <TicketLink key={relation.ticket.identifier} ticket={relation.ticket} onOpen={onOpen} className="leading-[1.4]" />)}</div>
                                </Section>
                            );
                        })}
                    </aside>
                </div>
            </div>
        </div>
    );
}
