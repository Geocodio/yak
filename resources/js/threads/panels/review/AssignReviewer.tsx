import { Popover } from '@base-ui/react/popover';
import { Button, Skeleton, cn } from '@geocodio/console-ui';
import { useState, type FormEvent } from 'react';
import { ReviewerList } from '@/components/threads/header/merge/MergeDialogs';
import { usePullRequestFlow } from '@/components/threads/header/merge/PullRequestFlow';
import { useContentEntrance } from '@/lib/useContentEntrance';
import { show as showPullRequests } from '@/routes/threads/pull-requests';
import { prefetchJson } from '@/threads/panels/useJson';
import type { PullRequestRow, ThreadPullRequestsData } from '@/types/thread-pull-requests';
import { ErrorLine } from './ReviewParts';
import type { ReviewView } from './reviewTab';

/** A short list needs no search. */
const SEARCH_ABOVE = 6;

function PeopleForm({ row, people, place, className }: { row: PullRequestRow; people: ThreadPullRequestsData['reviewerOptions']; place: string; className?: string }) {
    const flow = usePullRequestFlow();
    const asked = row.approval.requestedReviewers.map((login) => login.toLowerCase());
    const known = people.filter((person) => person.login.toLowerCase() !== row.authorLogin?.toLowerCase());
    // Somebody asked on GitHub who does not use Yak stays in the list, so the request can be taken back here too.
    const strangers = asked.filter((login) => !known.some((person) => person.login.toLowerCase() === login)).map((login) => ({ login, name: login, avatarUrl: null }));
    const options = [...known, ...strangers];
    const [picked, setPicked] = useState(() => options.filter(({ login }) => asked.includes(login.toLowerCase())).map(({ login }) => login));
    const [search, setSearch] = useState('');
    const added = picked.filter((login) => !asked.includes(login.toLowerCase()));
    const removed = asked.filter((login) => !picked.some((candidate) => candidate.toLowerCase() === login));
    const isSending = flow.assigning?.isSending === true;
    const problem = flow.assigning?.problem ?? null;
    const send = (event: FormEvent) => {
        event.preventDefault();
        flow.assign(row, added, removed);
    };

    if (options.length === 0) {
        return <p className={cn('m-0 px-1.5 py-1 text-[13px] text-muted', className)} data-testid={`${place}-nobody`}>Nobody to assign</p>;
    }

    return (
        <form onSubmit={send} className={className}>
            <fieldset disabled={isSending} className="m-0 border-0 p-0 disabled:opacity-60">
                <ReviewerList people={options} requested={asked} picked={picked} search={search} onSearch={setSearch} hasSearch={options.length > SEARCH_ABOVE} canRemove onToggle={(login) => setPicked((current) => (current.includes(login) ? current.filter((item) => item !== login) : [...current, login]))} />
            </fieldset>
            {problem !== null && <p role="alert" className="m-0 mt-2 px-1.5 text-[12.5px] leading-[18px] text-fail" data-testid={`${place}-problem`}>{problem}</p>}
            <div className="mt-2 flex justify-end">
                <Button type="submit" variant="primary" pending={isSending} disabled={added.length + removed.length === 0} className="max-sm:h-11" data-testid={`${place}-send`}>{asked.length > 0 ? 'Save' : 'Assign'}</Button>
            </div>
        </form>
    );
}

/** A button with the people who can review the pull request. GitHub asks whoever is ticked, as the person who presses it. */
export function AssignReviewer({ view, place, label, variant, className }: { view: ReviewView; /** Names the button; one picker is open at a time. */ place: string; label: string; variant: 'primary' | 'secondary' | 'tertiary'; className?: string }) {
    const flow = usePullRequestFlow();
    const row = flow.data?.pullRequests.find((candidate) => candidate.url === view.review.pullRequest.url) ?? null;
    const entrance = useContentEntrance(row === null);
    const prefetch = () => void prefetchJson(showPullRequests.url(flow.thread.id));

    return (
        <Popover.Root open={flow.assigning?.place === place} onOpenChange={(isOpen) => flow.openAssign(isOpen ? place : null)}>
            <Popover.Trigger render={<Button variant={variant} className={className} data-testid={place} onPointerEnter={prefetch} onFocus={prefetch} />}>{label}</Popover.Trigger>
            <Popover.Portal>
                <Popover.Positioner side="top" align="end" sideOffset={8} collisionPadding={12} className="z-50 outline-none">
                    <Popover.Popup aria-label={`Reviewers of #${view.review.pullRequest.number}`} className="ui-floating w-72 max-w-[calc(100vw-24px)] rounded-card border border-hair-strong bg-panel p-2 text-body shadow-overlay outline-none" data-testid={`${place}-people`}>
                        {row !== null && flow.data !== null ? (
                            <PeopleForm key={row.approval.requestedReviewers.join()} row={row} people={flow.data.reviewerOptions} place={place} className={entrance} />
                        ) : flow.error !== null || flow.data !== null ? (
                            <ErrorLine actions={<button type="button" onClick={flow.reload} className="cursor-pointer text-accent-text hover:underline" data-testid={`${place}-retry`}>Retry</button>} testId={`${place}-load-error`}>Couldn't load the people.</ErrorLine>
                        ) : (
                            <div className="grid gap-3 p-1.5" aria-busy="true" aria-label="Loading people" data-testid={`${place}-loading`}>
                                {[0, 1, 2].map((line) => <Skeleton key={line} className="h-4 w-4/5" />)}
                            </div>
                        )}
                    </Popover.Popup>
                </Popover.Positioner>
            </Popover.Portal>
        </Popover.Root>
    );
}
