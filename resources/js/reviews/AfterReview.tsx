import { Button, cn } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { Check } from 'lucide-react';
import { useState } from 'react';
import { REVIEWS_URL } from '@/commandPalette/globalActions';
import { JobFailure } from '@/components/async/JobFailure';
import { HerdYak } from '@/components/automations/HerdYak';
import { ActionLink } from '@/components/threads/header/merge/ui';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { ask, merge } from '@/routes/reviews';
import type { PossibleReviewer, ReviewPageProps } from '@/types/review-page';
import type { Outcome } from './FinishPanel';
import { firstName, useReview } from './ReviewContext';
import { reviewerFacts } from './ReviewHeader';
import { useFollowedRun, type FollowedRun } from './useFollowedRun';

const SENT: Record<Outcome, string> = { COMMENT: 'Comments sent', APPROVE: 'Approved', REQUEST_CHANGES: 'Changes requested' };

export type SentReview = { event: Outcome; comments: number; url: string | null };

const PAGE = 'flex min-h-0 flex-1 flex-col items-center justify-center gap-3 overflow-y-auto px-5 py-10 text-center';

/** The review is on GitHub: what it says, and the next pull request that waits. */
export function SentView({ sent, next }: { sent: SentReview; next: ReviewPageProps['next'] }) {
    const { pull } = useReview();

    return (
        <section className={PAGE} aria-live="polite" data-testid="review-sent">
            <HerdYak kind="plain" className="h-36 w-auto" />
            <h2 className="m-0 text-[17px] font-semibold">{SENT[sent.event]}</h2>
            <p className="m-0 text-[13.5px] text-muted">
                {firstName(pull.author.name)} sees it on {sent.url === null ? 'GitHub' : <a href={sent.url} target="_blank" rel="noreferrer" className="underline hover:text-body">GitHub</a>}
                {sent.comments > 0 && `, with ${sent.comments} ${sent.comments === 1 ? 'comment' : 'comments'}`}.
            </p>
            {next !== null && (
                <Link href={next.url} className="mt-2 inline-flex min-h-9 max-w-full items-center rounded-control bg-accent px-4 text-[13.5px] font-medium text-accent-ink hover:brightness-105 max-lg:min-h-11">
                    <span className="truncate">Next: {next.title}</span>
                </Link>
            )}
            <Link href={REVIEWS_URL} className="mt-1 text-[13px] text-muted hover:text-body hover:underline">All reviews</Link>
        </section>
    );
}

type NextStepProps = { repositoryName: string; reviewers: PossibleReviewer[]; asking: FollowedRun; mergeRun: ReviewPageProps['actionRuns']['merge']; isReviewed: boolean; onBack: () => void };

/** After a self-review: another person looks at it, or it merges. */
export function NextStep({ repositoryName, reviewers, asking, mergeRun, isReviewed, onBack }: NextStepProps) {
    const { pull, address, headSha } = useReview();
    const merging = useFollowedRun(mergeRun);
    const [picked, setPicked] = useState<string | null>(null);
    const isApproved = pull.reviewers.some(({ state }) => state === 'approved');
    const canMerge = pull.state === 'open' && !pull.isDraft && (!pull.needsApproval || isApproved);
    const known = new Set(pull.reviewers.map(({ person }) => person.login));
    const people = reviewers.filter(({ login }) => !known.has(login));
    const askedName = asking.done === null ? null : (reviewers.find(({ login }) => login === asking.done?.result?.login)?.name ?? null);
    const isMerged = pull.state === 'merged' || merging.done !== null;
    const steps = [
        { label: 'Self-review', state: isReviewed ? 'done' : 'skipped' },
        { label: 'Another person', state: isApproved ? 'done' : 'now' },
        { label: 'Merge', state: isMerged ? 'done' : canMerge ? 'now' : 'later' },
    ];

    return (
        <section className="min-h-0 flex-1 overflow-y-auto px-5 py-12 max-lg:py-6" data-testid="review-next-step">
            <div className="mx-auto flex max-w-[27rem] flex-col gap-4 text-[13.5px]">
                {isReviewed && <p role="status" className="m-0 flex items-center gap-1.5 font-medium text-ok"><Check size={14} aria-hidden /> Self-review saved</p>}
                <div>
                    <h2 className="m-0 text-[20px] font-semibold">{isMerged ? 'It is merged' : 'Who reviews it next?'}</h2>
                    {!isMerged && (
                        <p className="m-0 mt-1 text-muted">
                            {pull.needsApproval && !isApproved ? <><span className="font-mono text-[12.5px]">{repositoryName}</span> needs the approval of another person before it can merge.</> : 'Ask somebody, or merge it now.'}
                        </p>
                    )}
                </div>
                <ol className="m-0 grid list-none grid-cols-3 gap-1 p-0 text-[12.5px]" aria-label="The way to merge">
                    {steps.map(({ label, state }) => (
                        <li key={label} aria-current={state === 'now' ? 'step' : undefined} className={cn('border-t-2 pt-2', state === 'done' ? 'border-ok text-muted' : state === 'now' ? 'border-accent font-semibold' : 'border-hair text-muted')}>
                            {state === 'done' && <Check size={12} aria-hidden className="mr-1 inline" />}
                            {label}
                            <span className="sr-only">{state === 'done' ? ', done' : state === 'skipped' ? ', skipped' : ''}</span>
                        </li>
                    ))}
                </ol>
                {askedName !== null && <p role="status" className="m-0 rounded-card bg-ok-soft px-3 py-2.5">{askedName} gets the question on GitHub.</p>}
                {asking.failure !== null && <JobFailure title="GitHub did not take the question" message={asking.failure} />}
                {!isMerged && pull.state === 'open' && (people.length > 0 ? (
                    <>
                        <div role="radiogroup" aria-label="Reviewer" className="overflow-hidden rounded-card border border-hair bg-panel">
                            {people.map((person) => (
                                <label key={person.login} className={cn('flex cursor-pointer items-center gap-3 border-b border-hair px-3.5 py-2.5 last:border-b-0 hover:bg-panel-2 has-focus-visible:outline-2 has-focus-visible:-outline-offset-2 has-focus-visible:outline-accent', picked === person.login && 'bg-accent-soft hover:bg-accent-soft')}>
                                    <input type="radio" name="reviewer" value={person.login} checked={picked === person.login} onChange={() => setPicked(person.login)} className="sr-only" />
                                    <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} size={24} />
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate font-medium">{person.name}</span>
                                        <span className="block text-[12.5px] text-muted">{reviewerFacts(person).commits}</span>
                                    </span>
                                    <span className="shrink-0 text-[12.5px] text-muted">{reviewerFacts(person).waits}</span>
                                </label>
                            ))}
                        </div>
                        <Button variant="primary" className="w-full justify-center max-lg:h-11" disabled={picked === null} pending={asking.isPending} onClick={() => asking.start(ask(address), { login: picked })}>
                            {picked === null ? 'Pick a reviewer' : `Ask ${firstName(people.find(({ login }) => login === picked)?.name ?? picked)} for a review`}
                        </Button>
                    </>
                ) : (
                    <p className="m-0 text-muted">{pull.reviewers.length > 0 ? 'You asked everybody that Yak knows here.' : 'Yak knows nobody here to ask yet. You can ask somebody on GitHub.'} <a href={pull.url} target="_blank" rel="noreferrer" className="text-accent-text hover:underline">Open it on GitHub</a></p>
                ))}
                {merging.failure !== null && <JobFailure title="GitHub did not merge it" message={merging.failure} />}
                {!isMerged && canMerge && (
                    <Button className="w-full justify-center max-lg:h-11" onClick={() => merging.start(merge(address), { head_sha: headSha })} pending={merging.isPending}>
                        Merge it now
                    </Button>
                )}
                <div className="flex flex-wrap items-center gap-4">
                    <ActionLink href={REVIEWS_URL}>{isMerged ? 'All reviews' : 'Later'}</ActionLink>
                    <Button variant="link" onClick={onBack}>Look at the pull request again</Button>
                </div>
            </div>
        </section>
    );
}
