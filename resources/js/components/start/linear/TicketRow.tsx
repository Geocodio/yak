import { Link } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { STATE_LABELS, STATE_LINE_TONE } from '@/components/shell/threadStates';
import { ThreadStateIcon } from '@/components/shell/ThreadStateIcon';
import { isDone, isReadyToStart } from '@/lib/linearTickets';
import type { TicketDetail } from '@/lib/linearTicketView';
import { show } from '@/routes/threads';
import type { LinearTicket } from '@/types/linear';
import { LabelPill, PointsIcon, PriorityIcon, PullRequestChip, StateIcon } from './TicketMarks';

type Props = { ticket: LinearTicket; details: TicketDetail[]; isChild: boolean; isPicked: boolean; onOpen: () => void; onStart: () => void; onHover: () => void };

/** The whole row opens the ticket: the button of the title covers it. */
const COVER = 'cursor-pointer text-left after:absolute after:inset-0';

/**
 * A ticket to start, or one with a thread, is a full row with its button. Any other ticket is work that somebody does or
 * did already, so it takes one line and offers no start.
 */
export function TicketRow({ ticket, details, isChild, isPicked, onOpen, onStart, onHover }: Props) {
    const { thread } = ticket;
    const has = (detail: TicketDetail) => details.includes(detail);
    const row = cn('group relative flex gap-2 border-b border-hair pr-3 last:border-b-0 hover:bg-panel-2', isChild ? 'pl-[38px]' : 'pl-3.5');
    const branch = isChild && <span className="absolute left-7 top-0 h-1/2 w-[9px] rounded-bl-[5px] border-b border-l border-hair-strong" aria-hidden="true" />;
    const marks = (
        <>
            {has('priority') && <PriorityIcon priority={ticket.priority} />}
            <StateIcon state={ticket} />
        </>
    );

    if (isDone(ticket) || (thread === null && !isReadyToStart(ticket))) {
        return (
            <li className={cn(row, 'h-9 items-center text-[13px] max-sm:h-11')} data-testid={`linear-ticket-${ticket.identifier}`} onPointerEnter={onHover}>
                {branch}
                {marks}
                <span className="shrink-0 font-mono text-[11.5px] text-muted">{ticket.identifier}</span>
                <button type="button" onClick={onOpen} title={ticket.title} className={cn(COVER, 'min-w-0 flex-1 truncate text-body')}>{ticket.title}</button>
                {has('pull_request') && <PullRequestChip pullRequests={ticket.pullRequests} />}
            </li>
        );
    }

    return (
        <li className={cn(row, 'items-start py-2.5 [&>.linear-state]:mt-[2.5px] [&>svg]:mt-[1.5px]', isPicked && 'bg-[var(--accent-tint)]')} data-testid={`linear-ticket-${ticket.identifier}`} onPointerEnter={onHover}>
            {branch}
            {marks}
            <div className="min-w-0 flex-1 text-[13px] leading-[1.45]">
                <button type="button" onClick={onOpen} title={ticket.title} className={cn(COVER, 'line-clamp-2 font-medium text-pretty text-body')}>{ticket.title}</button>
                <p className="mt-[3px] flex flex-wrap items-center gap-x-2 gap-y-1 text-[12px] text-muted">
                    <span className="font-mono text-[11.5px]">{ticket.identifier}</span>
                    {thread !== null && (
                        <span className={cn('inline-flex min-w-0 items-center gap-1.5 font-medium', thread.ownerName === null && STATE_LINE_TONE[thread.state])}>
                            <ThreadStateIcon state={thread.state} />
                            <span className="truncate">{thread.ownerName !== null ? `${thread.ownerName} has a thread` : (thread.stateLine ?? STATE_LABELS[thread.state])}</span>
                        </span>
                    )}
                    {thread === null && has('labels') && ticket.labels.map((label) => <LabelPill key={label.name} label={label} />)}
                    {has('points') && ticket.estimate !== null && <span className="inline-flex items-center gap-1 tabular-nums"><PointsIcon /> {ticket.estimate}<span className="sr-only"> {ticket.estimate === 1 ? 'point' : 'points'}</span></span>}
                    {has('project') && ticket.projectName !== null && <span className="truncate">{ticket.projectName}</span>}
                    {has('cycle') && ticket.cycleSpan !== null && <span>{ticket.cycleSpan.label}</span>}
                    {thread === null && has('pull_request') && <PullRequestChip pullRequests={ticket.pullRequests} />}
                </p>
            </div>
            <span className="relative z-[1] self-center">
                {thread !== null ? (
                    <Link href={show.url(thread.id)} aria-label={`Open the thread of ${ticket.identifier}`}><Button variant="secondary" tabIndex={-1}>Open</Button></Link>
                ) : (
                    <Button variant="secondary" onClick={onStart} aria-pressed={isPicked} aria-label={isPicked ? `${ticket.identifier} is picked` : `Start a thread for ${ticket.identifier}`}>{isPicked ? 'Picked' : 'Start'}</Button>
                )}
            </span>
        </li>
    );
}
