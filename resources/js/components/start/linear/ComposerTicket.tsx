import { Button } from '@geocodio/console-ui';
import { Loader2, SquareCheck, X } from 'lucide-react';
import { formatAgoLong } from '@/lib/format';
import { startEffect } from '@/lib/linearTickets';
import type { LinearTicketText, PickedTicket } from '@/types/linear';
import type { LinearAnswer } from '@/types/threads';

const NOTICE = 'flex flex-wrap items-center gap-2.5 border-b border-hair bg-warn-soft px-3.5 py-2.5 text-[12.5px] leading-normal text-body';

/** The ticket a new thread starts from, on top of the composer, with whatever stands in the way of starting. */
export function ComposerTicket({ picked: { ticket }, answer, onRetry, onDrop, canStart, onStartAnyway }: { picked: PickedTicket; answer: LinearAnswer<LinearTicketText> | null; onRetry: () => void; onDrop: () => void; canStart: boolean; onStartAnyway: () => void }) {
    const text = answer?.data ?? null;
    const isGone = text === null && answer?.state === 'ready';
    const hasFailed = text === null && answer?.state === 'unreachable';
    const isReading = answer === null || answer.state === 'loading' || answer.state === 'refreshing';

    return (
        <>
            <div className="flex items-center gap-2.5 border-b border-hair bg-[var(--accent-tint)] py-2 pl-4 pr-2.5 text-[13px]" data-testid="composer-ticket">
                <SquareCheck size={16} className="shrink-0 text-accent-text" aria-hidden="true" />
                <span className="shrink-0 font-mono text-[11.5px] text-body">{ticket.identifier}</span>
                <span className="min-w-0 flex-1 truncate font-medium text-body" title={ticket.title}>{ticket.title}</span>
                {isReading && <span role="status" className="inline-flex shrink-0 items-center gap-1.5 text-[12px] text-muted"><Loader2 size={13} className="animate-spin motion-reduce:animate-none" aria-hidden="true" /> Reading</span>}
                <button type="button" onClick={onDrop} aria-label={`Remove ${ticket.identifier}`} className="inline-flex size-7 shrink-0 cursor-pointer items-center justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body max-sm:size-10">
                    <X size={15} aria-hidden="true" />
                </button>
            </div>
            {hasFailed && (
                <div role="alert" className={NOTICE} data-testid="composer-ticket-failed">
                    <p className="min-w-[200px] flex-1">Linear did not send the text of {ticket.identifier}. Your note is still here.</p>
                    <Button variant="secondary" onClick={onRetry}>Try again</Button>
                </div>
            )}
            {text !== null && answer?.state === 'unreachable' && (
                <div role="status" className={NOTICE} data-testid="composer-ticket-old">
                    <p className="min-w-[200px] flex-1">Could not reach Linear. Yak uses the text of {ticket.identifier}{answer.updatedAt === null ? ' that it read before' : ` from ${formatAgoLong(answer.updatedAt)}`}.</p>
                    <Button variant="secondary" onClick={onRetry}>Try again</Button>
                </div>
            )}
            {isGone && (
                <div role="alert" className={NOTICE} data-testid="composer-ticket-gone">
                    <p className="min-w-[200px] flex-1">Linear has {ticket.identifier} no longer, or Yak may not see it.</p>
                    <Button variant="secondary" onClick={onDrop}>Pick another</Button>
                </div>
            )}
            {text !== null && text.takenBy !== null && (
                <div role="alert" className={NOTICE} data-testid="composer-ticket-taken">
                    <p className="min-w-[200px] flex-1"><strong className="font-semibold">{text.takenBy} has {ticket.identifier} now.</strong> You can work on it too. The ticket stays with them.</p>
                    <Button variant="secondary" onClick={onDrop}>Pick another</Button>
                    <Button variant="secondary" onClick={onStartAnyway} disabled={!canStart}>Start anyway</Button>
                </div>
            )}
        </>
    );
}

/** What the start does to the ticket, and where the repository comes from. */
export function ComposerTicketEffect({ picked: { ticket, repository, movesTickets }, repo, takenBy }: { picked: PickedTicket; repo: string; takenBy: string | null }) {
    return (
        <p className="border-t border-hair px-3.5 py-2.5 text-[12.5px] leading-normal text-muted" data-testid="composer-ticket-effect">
            {repo === '' ? `Choose a repository for ${ticket.identifier}. ` : repo === repository ? `Repository from the last ${ticket.teamKey} ticket you started. ` : ''}
            {takenBy === null ? startEffect(ticket, movesTickets) : `${ticket.identifier} links to the new thread.`}
        </p>
    );
}
