import { Link, usePage } from '@inertiajs/react';
import { Badge, Button, cn } from '@geocodio/console-ui';
import { GitPullRequest, GitPullRequestDraft, RefreshCw, Unplug, WifiOff } from 'lucide-react';
import { useEffect, useRef, useState, type CSSProperties } from 'react';
import { useLiveProps } from '@/components/async/useLiveProps';
import { formatAgo } from '@/lib/format';
import { myPullRequests as myPullRequestsRoute, show } from '@/routes/threads';
import { reviewStateOf } from '@/components/threads/reviews/reviewAddress';
import { ownPullRequestLine, workOfPullRequest } from '@/threads/existingWork';
import type { Fetched } from '@/types/async';
import type { OpenPullRequest, PickedWork } from '@/types/existing-work';
import type { PageProps } from '@/types/shared';

const CARD = 'overflow-hidden rounded-xl border border-hair bg-panel';

/** The widths of the title and the detail line of each placeholder row. */
const PLACEHOLDER_ROWS = [
    ['w-[46%]', 'w-[24%]'],
    ['w-[61%]', 'w-[38%]'],
    ['w-[38%]', 'w-[19%]'],
];

const rowDelay = (milliseconds: number) => ({ '--row-delay': `${milliseconds}ms` }) as CSSProperties;

function PlaceholderRows() {
    return (
        <div className={cn(CARD, 'divide-y divide-hair')} role="status" aria-label="Looking for your open pull requests" data-testid="my-pull-requests-loading">
            {PLACEHOLDER_ROWS.map(([title, detail], index) => (
                <div key={title} className="flex h-[57px] items-center gap-3 pl-3.5 pr-3" style={rowDelay(index * 130)}>
                    <span className="pull-request-placeholder size-[15px] rounded-full" />
                    <span className="grid flex-1 gap-[9px]">
                        <span className={cn('pull-request-placeholder h-2.5 rounded-[5px]', title)} />
                        <span className={cn('pull-request-placeholder h-2 rounded-[5px] opacity-70', detail)} />
                    </span>
                    <span className="pull-request-placeholder h-8 w-[82px] rounded-lg opacity-60" />
                </div>
            ))}
        </div>
    );
}

function NoAnswer({ onRetry }: { onRetry: () => void }) {
    return (
        <div className={cn(CARD, 'flex items-center gap-3 py-3 pl-3.5 pr-3')} role="alert" data-testid="my-pull-requests-failed">
            <span className="grid size-[34px] shrink-0 place-items-center rounded-[10px] bg-panel-2 text-muted">
                <Unplug size={17} aria-hidden="true" />
            </span>
            <div className="min-w-0 flex-1 text-[13px] leading-[1.45]">
                <p className="font-medium text-body">GitHub did not answer</p>
                <p className="text-[12px] text-muted">Your pull requests are not here yet. You can still start a new thread.</p>
            </div>
            <Button variant="secondary" onClick={onRetry}>Try again</Button>
        </div>
    );
}

/**
 * The viewer's open pull requests, last on the start screen. The page brings what a job read from GitHub last time
 * (`fetched`), so the list is there from the first frame and only its rows change when the job reads again; the page
 * reloads the prop when the job is done. Placeholders show while nothing is read yet, and the section leaves when there
 * is nothing to list.
 */
/** The home screen shows the newest few; the sidebar lists them all. */
const HOME_PULL_REQUESTS = 5;

export function MyPullRequests({ fetched, onContinue }: { fetched: Fetched<OpenPullRequest[]>; onContinue: (work: PickedWork) => void }) {
    const remembered = fetched.data;
    const userId = usePage<PageProps>().props.auth.user?.id;
    const [pullRequests, setPullRequests] = useState(remembered);
    const [isRetrying, setIsRetrying] = useState(false);
    const hasFailed = fetched.state === 'unreachable' && fetched.data === null && !isRetrying;
    const [isEntering, setIsEntering] = useState(false);
    const [isLeaving, setIsLeaving] = useState(false);
    const sectionRef = useRef<HTMLElement>(null);
    const shown = useRef(remembered);
    const waiting = useRef<OpenPullRequest[] | null>(null);
    const isPointerInside = useRef(false);

    const showAnswer = (answer: OpenPullRequest[]) => {
        const hadRows = (shown.current?.length ?? 0) > 0;
        const hadSection = shown.current === null || hadRows;
        waiting.current = null;
        shown.current = answer;

        if (answer.length === 0) {
            setIsLeaving(hadSection);
        } else {
            setIsEntering(!hadRows);
            setPullRequests(answer);
        }
    };

    /** Rows never change under a pointer or the keyboard focus: the answer waits until both are gone. */
    const showWaitingAnswer = (focused: EventTarget | null) => {
        if (waiting.current !== null && !isPointerInside.current && !sectionRef.current?.contains(focused as Node | null)) {
            showAnswer(waiting.current);
        }
    };

    useLiveProps({ channel: userId === undefined ? null : `user.${userId}`, props: ['myPullRequests'], isWaiting: fetched.state !== 'ready' || isRetrying });

    useEffect(() => {
        setIsRetrying(false);

        if (fetched.data === null) {
            return;
        }

        waiting.current = fetched.data;

        if ((shown.current?.length ?? 0) === 0) {
            showAnswer(fetched.data);
        } else {
            showWaitingAnswer(document.activeElement);
        }
        // Only a new answer from the page matters.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [fetched.data]);

    const retry = () => {
        // The button goes away, so the focus stays with its section.
        sectionRef.current?.focus();
        setIsRetrying(true);
        void fetch(myPullRequestsRoute.url({ query: { retry: 1 } }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    };

    if (pullRequests?.length === 0) {
        return null;
    }

    return (
        <section
            ref={sectionRef}
            tabIndex={-1}
            className={cn('mt-6 w-full outline-none', isLeaving && 'pull-requests-leave')}
            aria-labelledby="my-pull-requests-title"
            onPointerEnter={() => (isPointerInside.current = true)}
            onPointerLeave={() => {
                isPointerInside.current = false;
                showWaitingAnswer(document.activeElement);
            }}
            onBlur={(event) => showWaitingAnswer(event.relatedTarget)}
            onAnimationEnd={(event) => event.target === event.currentTarget && setPullRequests([])}
            data-testid="my-pull-requests"
        >
            <div className="mb-2 flex items-center gap-2">
                <h2 id="my-pull-requests-title" className="start-glow flex-1 text-[13px] font-semibold text-body">Or continue one of your pull requests</h2>
                {fetched.state === 'refreshing' && fetched.updatedAt !== null && (
                    <span role="status" className="start-glow flex items-center gap-1.5 text-[12px] text-muted" data-testid="my-pull-requests-refreshing">
                        <RefreshCw size={12} className="animate-spin motion-reduce:animate-none" aria-hidden="true" />
                        {formatAgo(fetched.updatedAt)}
                    </span>
                )}
            </div>
            {fetched.state === 'unreachable' && fetched.data !== null && (
                <div role="status" className="mb-2 flex items-center gap-2 rounded-card border border-hair bg-panel bg-linear-to-r from-warn-soft to-warn-soft px-3.5 py-2 text-[12.5px] text-body" data-testid="my-pull-requests-stale">
                    <WifiOff size={13} className="shrink-0 text-warn" aria-hidden="true" />
                    <span className="min-w-0 flex-1">Could not reach GitHub.{fetched.updatedAt !== null && ` List from ${formatAgo(fetched.updatedAt)}.`}</span>
                    <Button onClick={retry}>Retry</Button>
                </div>
            )}
            {pullRequests === null ? (
                hasFailed ? <NoAnswer onRetry={retry} /> : <PlaceholderRows />
            ) : (
                <ul className={cn(CARD, 'divide-y divide-hair')}>
                    {pullRequests.slice(0, HOME_PULL_REQUESTS).map((pullRequest, index) => {
                        const Icon = pullRequest.isDraft ? GitPullRequestDraft : GitPullRequest;
                        const reviewState = reviewStateOf(pullRequest.review);

                        return (
                            <li key={pullRequest.url} className={cn('flex items-center gap-3 py-2.5 pl-3.5 pr-3', isEntering && 'row-enter')} style={isEntering ? { animationDelay: `${index * 45}ms` } : undefined}>
                                <Icon size={15} className={pullRequest.isDraft ? 'shrink-0 text-muted' : 'shrink-0 text-ok'} aria-hidden="true" />
                                <div className="min-w-0 flex-1 text-[13px] leading-[1.45]">
                                    <a href={pullRequest.url} target="_blank" rel="noreferrer" className="block truncate font-medium text-body hover:underline" title={pullRequest.title}>{pullRequest.title}</a>
                                    <p className="truncate text-[12px] text-muted">{ownPullRequestLine(pullRequest)}</p>
                                </div>
                                {reviewState !== null && <Badge tone={reviewState.tone} data-testid={`my-pull-request-review-${pullRequest.number}`}>{reviewState.label}</Badge>}
                                {pullRequest.thread?.isVisible ? (
                                    <Link href={show.url(pullRequest.thread.id)} aria-label={`Open thread of #${pullRequest.number}`}><Button variant="secondary" tabIndex={-1}>Open thread</Button></Link>
                                ) : (
                                    <Button variant="secondary" onClick={() => onContinue(workOfPullRequest(pullRequest))} aria-label={`Continue #${pullRequest.number}`}>Continue</Button>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}
