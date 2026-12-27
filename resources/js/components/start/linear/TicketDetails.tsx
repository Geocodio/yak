import { Link } from '@inertiajs/react';
import { Button, Skeleton, cn } from '@geocodio/console-ui';
import { ArrowLeft, ExternalLink, Unplug } from 'lucide-react';
import { Prose } from '@/components/Prose';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { useLinearAnswer } from '@/components/threads/linear/useLinearAnswer';
import { formatAgoLong } from '@/lib/format';
import { stateDotClass } from '@/lib/linearIssues';
import { isDone, priorityLabel, startEffect } from '@/lib/linearTickets';
import { show as showThread } from '@/routes/threads';
import { show } from '@/routes/threads/linear-tickets';
import type { LinearTicket, LinearTicketText } from '@/types/linear';
import { PanelMessage } from './PanelMessage';

/** One ticket with its text and its latest comments, and the way to its thread. */
export function TicketDetails({ ticket, movesTickets, onStart, onBack }: { ticket: LinearTicket; movesTickets: boolean; onStart: () => void; onBack: () => void }) {
    const { answer, retry } = useLinearAnswer<LinearTicketText>(show.url(ticket.identifier));
    const text = answer?.data ?? null;
    const facts = [priorityLabel(ticket), ticket.estimate === null ? null : `${ticket.estimate} ${ticket.estimate === 1 ? 'point' : 'points'}`, ticket.projectName, ...(text?.labels ?? []), text?.takenBy ? `Assigned to ${text.takenBy}` : ticket.isMine ? 'Assigned to you' : 'Unassigned'].filter((fact) => fact !== null);

    return (
        <div className="flex min-h-0 flex-1 flex-col" data-testid="linear-ticket-details">
            <div className="flex items-center gap-2 border-b border-hair py-2.5 pl-2 pr-3.5">
                <button type="button" autoFocus onClick={onBack} aria-label="Back to the list" className="inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body max-sm:size-11">
                    <ArrowLeft size={16} aria-hidden="true" />
                </button>
                <span className="flex-1 font-mono text-[12px] text-body">{ticket.identifier}</span>
                <a href={ticket.url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1.5 text-[12.5px] font-medium text-muted hover:text-body hover:underline">
                    Open in Linear <ExternalLink size={13} aria-hidden="true" />
                </a>
            </div>
            <div className="min-h-0 flex-1 overflow-y-auto px-4 py-4">
                <h3 className="text-[17px] font-semibold leading-[1.35] tracking-[-0.01em] text-balance text-body">{ticket.title}</h3>
                <ul className="mb-3.5 mt-3 flex flex-wrap gap-1.5 text-[12px] text-muted">
                    <li className="inline-flex items-center gap-1.5 rounded-control border border-hair px-2 py-0.5">
                        <span className={cn('size-[9px] rounded-full', stateDotClass(ticket.stateType))} aria-hidden="true" />
                        {ticket.stateName}
                    </li>
                    {facts.map((fact) => <li key={fact} className="rounded-control border border-hair px-2 py-0.5">{fact}</li>)}
                </ul>
                {text !== null ? (
                    <>
                        {text.bodyHtml === '' ? <p className="text-[13px] text-muted">The ticket has no text.</p> : <Prose html={text.bodyHtml} />}
                        {text.comments.length > 0 && (
                            <section className="mt-5" aria-labelledby="linear-ticket-comments">
                                <h4 id="linear-ticket-comments" className="mb-2.5 text-[12.5px] font-semibold text-muted">Latest comments</h4>
                                <ul className="grid gap-3.5">
                                    {text.comments.map((comment) => (
                                        <li key={`${comment.author}${comment.createdAt}`} className="flex gap-2.5">
                                            <PersonAvatar name={comment.author} size={24} />
                                            <div className="min-w-0 flex-1 text-[13px]">
                                                <p><span className="font-medium text-body">{comment.author}</span> <span className="text-[12px] text-muted">{formatAgoLong(comment.createdAt)}</span></p>
                                                <Prose html={comment.html} className="text-[13px]" />
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        )}
                    </>
                ) : answer?.state === 'unreachable' ? (
                    <div className="-mx-3.5"><PanelMessage icon={Unplug} title="Linear did not answer" testId="linear-ticket-failed" isAlert action={<Button variant="secondary" onClick={retry}>Try again</Button>}>The text of the ticket is not here yet.</PanelMessage></div>
                ) : answer?.state === 'ready' ? (
                    <p className="text-[13px] text-muted">Linear has this ticket no longer, or Yak may not see it.</p>
                ) : (
                    <div role="status" aria-label="Reading the ticket" className="grid gap-2.5">
                        {['w-full', 'w-11/12', 'w-3/5'].map((width) => <Skeleton key={width} className={`h-3.5 ${width}`} />)}
                    </div>
                )}
            </div>
            <div className="flex items-center gap-2 border-t border-hair px-3.5 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
                <span className="flex-1 text-[12px] text-muted">{ticket.thread === null && !isDone(ticket) && !ticket.isMine && startEffect(ticket, movesTickets)}</span>
                {ticket.thread !== null ? (
                    <Link href={showThread.url(ticket.thread.id)}><Button variant="primary" tabIndex={-1}>Open thread</Button></Link>
                ) : !isDone(ticket) && <Button variant="primary" onClick={onStart}>Start thread</Button>}
            </div>
        </div>
    );
}
