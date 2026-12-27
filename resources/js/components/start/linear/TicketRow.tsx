import { Link } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { STATE_LABELS, STATE_LINE_TONE } from '@/components/shell/threadStates';
import { ThreadStateIcon } from '@/components/shell/ThreadStateIcon';
import { stateDotClass } from '@/lib/linearIssues';
import { isDone, priorityLabel } from '@/lib/linearTickets';
import { show } from '@/routes/threads';
import type { LinearTicket } from '@/types/linear';

export function TicketRow({ ticket, isPicked, onOpen, onStart }: { ticket: LinearTicket; isPicked: boolean; onOpen: () => void; onStart: () => void }) {
    const { thread } = ticket;
    const priority = priorityLabel(ticket);

    return (
        <li className={cn('flex items-center gap-[11px] border-b border-hair py-2.5 pl-3.5 pr-3 last:border-b-0', isPicked && 'bg-[var(--accent-tint)]')} data-testid={`linear-ticket-${ticket.identifier}`}>
            <span role="img" aria-label={ticket.stateName} title={ticket.stateName} className={cn('size-[9px] shrink-0 rounded-full', stateDotClass(ticket.stateType))} />
            <div className="min-w-0 flex-1 text-[13px] leading-[1.45]">
                <button type="button" onClick={onOpen} title={ticket.title} className="line-clamp-2 cursor-pointer text-left font-medium text-pretty text-body hover:underline">{ticket.title}</button>
                <p className="mt-px flex flex-wrap items-center gap-x-2.5 gap-y-px text-[12px] text-muted">
                    <span className="font-mono text-[11.5px]">{ticket.identifier}</span>
                    {thread !== null ? (
                        <span className={cn('inline-flex min-w-0 items-center gap-1.5 font-medium', thread.ownerName === null && STATE_LINE_TONE[thread.state])}>
                            <ThreadStateIcon state={thread.state} />
                            <span className="truncate">{thread.ownerName !== null ? `${thread.ownerName} has a thread` : (thread.stateLine ?? STATE_LABELS[thread.state])}</span>
                        </span>
                    ) : (
                        <>
                            {priority !== null && <span className={cn(ticket.priority === 1 && 'font-semibold text-fail', ticket.priority === 2 && 'font-semibold text-body')}>{priority}</span>}
                            {ticket.stateType === 'started' && <span>{ticket.stateName} in Linear</span>}
                            {ticket.estimate !== null && <span>{ticket.estimate} {ticket.estimate === 1 ? 'point' : 'points'}</span>}
                        </>
                    )}
                </p>
            </div>
            {thread !== null ? (
                <Link href={show.url(thread.id)} aria-label={`Open the thread of ${ticket.identifier}`}><Button variant="secondary" tabIndex={-1}>Open</Button></Link>
            ) : !isDone(ticket) && <Button variant="secondary" onClick={onStart} aria-pressed={isPicked} aria-label={isPicked ? `${ticket.identifier} is picked` : `Start a thread for ${ticket.identifier}`}>{isPicked ? 'Picked' : 'Start'}</Button>}
        </li>
    );
}
