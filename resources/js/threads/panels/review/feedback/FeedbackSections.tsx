import { Badge, Button, Skeleton, cn } from '@geocodio/console-ui';
import { Check, ExternalLink, Loader2 } from 'lucide-react';
import { Fragment, useState } from 'react';
import { YakAvatar } from '@/components/brand/YakAvatar';
import { useNow } from '@/components/threads/board/useNow';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { clockTime } from '@/components/threads/reviews/reviewWords';
import { formatAgoLong } from '@/lib/format';
import type { FeedbackAuthor, FeedbackItem, FeedbackPerson, ThreadFeedback } from '@/types/feedback';
import { ErrorLine } from '../ReviewParts';
import { FeedbackItemRow, type FeedbackItemContext } from './FeedbackItemRow';
import { VERDICTS, nameIn } from './feedbackWords';
import type { FeedbackActions } from './useFeedbackActions';

/** Asks somebody on GitHub to look again, as the person who presses. */
export function AskAgainButton({ login, label, isAsking, actions, variant, testId }: { login: string; label: string; isAsking: boolean; actions: FeedbackActions; variant: 'primary' | 'secondary'; testId: string }) {
    const [isSending, setIsSending] = useState(false);

    return (
        <Button
            variant={variant}
            className="max-sm:h-11"
            pending={isSending || isAsking}
            onClick={() => {
                setIsSending(true);
                void actions.askAgain(login).then(() => setIsSending(false));
            }}
            data-testid={testId}
        >
            {label}
        </Button>
    );
}

export type FeedbackFilter = { name: string; label: string; open: number; person?: FeedbackAuthor; isYak?: boolean; isDone?: boolean; isWorking?: boolean };

/** Everybody who has a say about the pull request. A press shows only what that one said; the number is what is still open. */
export function FeedbackFilters({ filters, active, onPick }: { filters: FeedbackFilter[]; active: string; onPick: (name: string) => void }) {
    return (
        <div role="group" aria-label="Show what one said" className="flex shrink-0 gap-1.5 overflow-x-auto border-b border-hair bg-panel px-4 py-2 [scrollbar-width:none]" data-testid="feedback-filters">
            {filters.map(({ name, label, open, person, isYak = false, isDone = false, isWorking = false }) => (
                <button key={name} type="button" aria-pressed={name === active} onClick={() => onPick(name === active ? 'all' : name)} className={cn('inline-flex h-8 flex-none cursor-pointer items-center gap-1.5 rounded-pill border px-2.5 text-[12.5px] whitespace-nowrap focus-visible:outline-2 focus-visible:outline-accent max-sm:h-11 max-sm:px-3.5', name === active ? 'border-hair-strong bg-panel-2 font-medium text-body' : 'border-hair text-muted hover:bg-panel-2 hover:text-body')} data-testid={`feedback-filter-${name}`}>
                    {person !== undefined && <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} size={18} />}
                    {isYak && <YakAvatar className="size-[18px] rounded-[5px] [&>*]:size-3.5" />}
                    {label}
                    {open > 0 ? <span className="tabular-nums">{open}<span className="sr-only"> open</span></span> : isWorking ? <Loader2 size={12} aria-label="Working" className="animate-spin text-info motion-reduce:animate-none" /> : isDone && <Check size={13} aria-label="Nothing open" className="text-ok" />}
                </button>
            ))}
        </div>
    );
}

/** GitHub did not answer: what stands below is what Yak knew, and when. */
export function LoadNote({ feedback, actions, canAct }: { feedback: ThreadFeedback; actions: FeedbackActions; canAct: boolean }) {
    const refusal = actions.refusals.sync;

    const isRetrying = feedback.load === 'retrying';

    return feedback.load !== 'failed' && !isRetrying && refusal === undefined ? null : (
        <div className="shrink-0 border-b border-hair bg-warn-soft px-5 py-1 @max-[640px]:px-4">
            <ErrorLine actions={canAct && <Button variant="secondary" className="max-sm:h-11" disabled={isRetrying} onClick={() => void actions.sync()} data-testid="feedback-retry">{isRetrying ? 'Trying again' : 'Try again'}</Button>} testId="feedback-load-failed">
                {refusal ?? (feedback.syncedAt === null ? 'GitHub does not answer. Yak could not read what people said yet.' : `GitHub does not answer. This is what Yak knew at ${clockTime(feedback.syncedAt)}.`)}
            </ErrorLine>
        </div>
    );
}

export function PeopleLoading() {
    return (
        <div className="grid gap-3 px-5 py-4 @max-[640px]:px-4" role="status" data-testid="feedback-loading">
            <span className="sr-only">Yak reads what people said on GitHub</span>
            <div className="flex items-center gap-2"><Skeleton className="size-6 rounded-pill" /><Skeleton className="h-3.5 w-32" /></div>
            <Skeleton className="ml-6 h-3 w-4/5" />
            <Skeleton className="ml-6 h-3 w-3/5" />
        </div>
    );
}

/** This many finished comments still stand in the list by themselves. */
const DONE_SHOWN = 3;

const VERDICT_WORDS = { approved: 'approved it', changes_requested: 'asked for changes', commented: 'commented', dismissed: 'review dismissed', comment: 'commented on the pull request' } as const;

/** What one person said, the newest review first. */
export function PersonSection({ person, items, context, selected, isAlone, isAskedOnTop, onToggle }: { person: FeedbackPerson; items: FeedbackItem[]; context: FeedbackItemContext; selected: string | null; /** Only this person shows, so nothing is folded. */ isAlone: boolean; /** The button to ask again stands on top of the tab. */ isAskedOnTop: boolean; onToggle: (key: string) => void }) {
    const { author, reviews, verdict } = person;
    const now = useNow(true);
    const [showsDone, setShowsDone] = useState(false);
    const mine = items.filter((item) => item.author.login === author.login);
    const done = mine.filter(({ isOpen }) => !isOpen);
    const folded = isAlone || showsDone || done.length <= DONE_SHOWN ? [] : done.filter(({ key }) => key !== selected).map(({ key }) => key);
    const latest = reviews[0]?.at ?? null;
    const name = author.isViewer ? 'You' : author.name;
    const runs = reviews.map((review) => ({ ...review, items: review.itemKeys.flatMap((key) => mine.filter((item) => item.key === key && !folded.includes(key))) }));
    const problem = context.actions.refusals[`ask:${author.login}`] ?? (person.askAgain?.status === 'failed' ? person.askAgain.message : null);

    return (
        <section aria-label={name} className="border-t border-hair first:border-t-0" data-testid={`feedback-person-${author.login}`}>
            <div className="flex flex-wrap items-center gap-x-2 gap-y-1 px-5 pt-3 pb-1 @max-[640px]:px-4">
                <PersonAvatar name={author.name} avatarUrl={author.avatarUrl} size={24} />
                <h3 className="m-0 min-w-0 text-[14px] leading-6 font-semibold [overflow-wrap:anywhere] text-body">{name}</h3>
                {person.isOutside && <Badge data-testid={`feedback-outside-${author.login}`}>From outside</Badge>}
                {verdict !== null && <span className={cn('inline-flex h-5 items-center rounded-pill px-2 text-[11.5px] font-medium whitespace-nowrap', VERDICTS[verdict].className)} data-testid={`feedback-verdict-${author.login}`}>{VERDICTS[verdict].word}</span>}
                {latest !== null && <time dateTime={latest} title={clockTime(latest)} className="text-[12px] text-muted">{formatAgoLong(latest, now)}</time>}
                {person.isAsked && <span className="text-[12px] text-muted">{reviews.length === 0 ? 'Asked for a review' : 'Asked to look again'}{person.askedAt === null ? '' : ` ${formatAgoLong(person.askedAt, now)}`}</span>}
                {person.canAskAgain && context.canAct && !isAskedOnTop && <span className="ml-auto"><AskAgainButton login={author.login} label="Ask to look again" isAsking={person.askAgain?.status === 'pending'} actions={context.actions} variant="secondary" testId={`feedback-ask-again-${author.login}`} /></span>}
            </div>
            {problem !== null && !isAskedOnTop && <div className="px-5 @max-[640px]:px-4"><ErrorLine testId={`feedback-ask-failed-${author.login}`}>{problem}</ErrorLine></div>}
            {reviews.length === 0 && (
                <p className="m-0 px-5 pb-3 text-[13px] leading-5 text-muted @max-[640px]:px-4" data-testid={`feedback-waits-${author.login}`}>You see what {nameIn(author)} {author.isViewer ? 'say' : 'says'} here, and in the conversation.</p>
            )}
            <div className="px-3 pb-3 empty:hidden @max-[640px]:px-2">
                {runs.map((review, index) => (
                    <Fragment key={review.key}>
                        {index > 0 && review.items.length > 0 && <p className="m-0 mx-2 mt-2 mb-0.5 text-[12px] leading-5 text-muted">Before that, {VERDICT_WORDS[review.verdict]}{review.at === null ? '' : ` ${formatAgoLong(review.at, now)}`}</p>}
                        {review.items.length > 0 && (
                            <ul className="m-0 grid list-none gap-0.5 p-0">
                                {review.items.map((item) => <FeedbackItemRow key={item.key} item={item} isOpen={item.key === selected} onToggle={() => onToggle(item.key)} context={context} />)}
                            </ul>
                        )}
                    </Fragment>
                ))}
                {folded.length > 0 && <button type="button" onClick={() => setShowsDone(true)} className="mx-2 mt-1 inline-flex min-h-6 cursor-pointer items-center gap-1 rounded-control text-[12.5px] text-muted hover:text-body hover:underline focus-visible:outline-2 focus-visible:outline-accent max-sm:min-h-11" data-testid={`feedback-show-done-${author.login}`}><Check size={13} aria-hidden /> Show {folded.length} finished</button>}
                {mine.length === 0 && reviews[0]?.url != null && <a href={reviews[0].url} target="_blank" rel="noreferrer" className="mx-2 inline-flex min-h-6 items-center gap-1 text-[12.5px] text-accent-text hover:underline max-sm:min-h-11">Open on GitHub <ExternalLink size={11} aria-hidden /></a>}
            </div>
        </section>
    );
}
