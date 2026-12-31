import { Popover } from '@base-ui/react/popover';
import { Link, router } from '@inertiajs/react';
import { Button, Menu, Skeleton, Tooltip, toast } from '@geocodio/console-ui';
import { ChevronDown, ExternalLink, GitPullRequest, Globe, Video } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { SmoothHeight } from '@/components/SmoothHeight';
import { useContentEntrance } from '@/lib/useContentEntrance';
import { NOTHING_TO_PUBLISH } from '@/commandPalette/pullRequestAvailability';
import { RUN_KIND, useRunFailure, useThreadRun } from '@/components/threads/actions/threadActionRuns';
import { OWN_MENU } from '@/components/threads/header/pullRequestFamily';
import { usePullRequestFlow } from '@/components/threads/header/merge/PullRequestFlow';
import { MenuLine, SinglePullRequestMenu } from '@/components/threads/header/merge/PullRequestMenu';
import { ReviewPageLink } from '@/components/threads/header/merge/ReviewPageLink';
import { reviewPageLabel } from '@/components/threads/header/merge/statusRows';
import { ActionButton, Spinner } from '@/components/threads/header/merge/ui';
import { show as showThread } from '@/routes/threads';
import { store as storeMessage } from '@/routes/threads/messages';
import { store } from '@/routes/threads/pull-request';
import { show as showPullRequests } from '@/routes/threads/pull-requests';
import { useReviewCodeActions } from '@/threads/panels/review/reviewFocus';
import { ReviewStatusChip } from '@/threads/panels/review/ReviewStatusParts';
import { prefetchJson } from '@/threads/panels/useJson';
import { PUBLIC_PULL_REQUEST_LABEL, usePublicRepoLimits } from '@/threads/usePublicRepoLimits';
import type { PullRequestReview } from '@/types/reviews';
import type { ThreadData } from '@/types/threads';

const REQUEST_TEXT = 'Record a walkthrough video and screenshots of this change.';

/** Sends the visible request; Claude receives the full recording prompt from the server. */
export function requestWalkthrough(threadId: string, intent: 'record_walkthrough' | 'record_walkthrough_and_open_pr', acknowledgePrivate: boolean) {
    router.post(
        storeMessage.url(threadId),
        { message: REQUEST_TEXT, intent, ...(acknowledgePrivate ? { acknowledged_private_publish: true } : {}) },
        { preserveScroll: true },
    );
}

function recordItem(thread: ThreadData, isRecording: boolean, onSelect: () => void) {
    return { key: 'record', label: isRecording ? 'Recording walkthrough' : 'Record walkthrough', icon: <Video size={14} />, disabled: isRecording || thread.runnerState === 'busy', onSelect, testId: 'record-walkthrough' };
}

/** Asks the server to open the PR; the job's outcome arrives through the thread's `pullRequestOpening`. */
export function requestPullRequest(threadId: string, acknowledgePrivate: boolean, onFinish?: () => void) {
    toast.info('Opening the pull request', { description: 'Yak is pushing the branch and creating it on GitHub.' });
    router.post(store.url(threadId), acknowledgePrivate ? { acknowledged_private_publish: true } : {}, {
        preserveScroll: true,
        onError: () => toast.error('Could not open the pull request', { description: 'Yak could not start it. Try again in a moment.' }),
        onCancel: onFinish,
        onFinish,
    });
}

/** The header's pull request button while the change waits for a co-owner and no PR exists yet. */
export function HeldPullRequestButton() {
    return (
        <span className="inline-flex h-8 shrink-0 items-center gap-2 rounded-[8px] border border-hair bg-panel px-3 text-[13px] font-medium text-body" data-testid="pull-request-held">
            <GitPullRequest size={13} aria-hidden />
            Pull request
            <span className="inline-flex h-[18px] items-center rounded-pill bg-warn-soft px-2 text-[11.5px] text-warn lg:@max-[62rem]:sr-only">Held for a co-owner</span>
        </span>
    );
}

const chevronClass = 'h-8 w-8 shrink-0 justify-center rounded-l-none rounded-r-[8px] p-0';

/**
 * Opens the pull request for the thread's branch. On a private thread the click itself is the
 * owner's agreement to publish, so it sends the acknowledgement. The arrow next to the
 * button also records a walkthrough, with or without opening the PR afterwards. The header
 * shows the primary variant; the Changes view's phone bar shows it too.
 */
export function OpenPullRequestButton({ thread, publishWarning, variant = 'primary', className, isRecording = false }: { thread: ThreadData; publishWarning: boolean; variant?: 'primary' | 'secondary'; className?: string; isRecording?: boolean }) {
    const [processing, setProcessing] = useState(false);
    const isPublicRepo = usePublicRepoLimits() !== undefined;
    const openLabel = isPublicRepo ? PUBLIC_PULL_REQUEST_LABEL : 'Open PR';
    const OpenIcon = isPublicRepo ? Globe : GitPullRequest;
    const openRun = useThreadRun(RUN_KIND.openPullRequest);
    const isOpening = processing || openRun?.status === 'pending' || thread.pullRequestOpening?.state === 'opening';
    useRunFailure(openRun, (failed) => toast.error('Could not open the pull request', { description: failed.message ?? 'Try again in a moment.' }));
    const openingKey = `${thread.pullRequestOpening?.state ?? 'none'}:${thread.pullRequestOpening?.at ?? ''}`;

    // The request's own visit can be cut short by a live reload, so the server's opening state takes over as soon as it changes.
    useEffect(() => {
        setProcessing(false);
    }, [openingKey]);

    const submit = () => {
        setProcessing(true);
        requestPullRequest(thread.id, publishWarning, () => setProcessing(false));
    };

    if (thread.pullRequestOpening?.state === 'held') {
        return <HeldPullRequestButton />;
    }

    const hasNothingToPublish = thread.hasNothingToPublish === true;
    const triggerClass = variant === 'primary' ? 'border border-l border-accent bg-accent text-accent-ink hover:opacity-90' : 'border border-hair bg-panel text-body hover:bg-panel-2';

    const openButton = (
        <Button variant={variant} icon={<OpenIcon size={13} />} pending={isOpening} disabled={isOpening || hasNothingToPublish} onClick={submit} className={`${className ?? ''} rounded-r-none`} data-testid="open-pull-request">
            {isOpening ? (isPublicRepo ? 'Opening public pull request…' : 'Opening PR…') : openLabel}
        </Button>
    );

    return (
        <span className="inline-flex" data-testid="open-pull-request-split">
            {hasNothingToPublish ? (
                // A disabled button takes no focus, so the reason sits on its wrapper.
                <Tooltip label={NOTHING_TO_PUBLISH} side="bottom">
                    <span className="inline-flex rounded-l-[8px]" tabIndex={0} data-testid="open-pull-request-reason">{openButton}</span>
                </Tooltip>
            ) : (
                openButton
            )}
            <Menu
                trigger={<ChevronDown size={14} aria-hidden />}
                aria-label={isPublicRepo ? 'More ways to open a public pull request' : 'More ways to open a PR'}
                align="end"
                items={[
                    { key: 'open', label: openLabel, icon: <OpenIcon size={14} />, disabled: hasNothingToPublish, onSelect: submit, testId: 'open-pull-request-menu-open' },
                    recordItem(thread, isRecording, () => requestWalkthrough(thread.id, 'record_walkthrough', false)),
                    { key: 'record-open', label: isPublicRepo ? 'Record walkthrough & open public pull request' : 'Record walkthrough & open PR', icon: <Video size={14} />, disabled: hasNothingToPublish || isRecording || thread.runnerState === 'busy', onSelect: () => requestWalkthrough(thread.id, 'record_walkthrough_and_open_pr', publishWarning), testId: 'record-walkthrough-and-open-pull-request' },
                ]}
                className={`${chevronClass} ${triggerClass}`}
                data-testid="open-pull-request-menu"
            />
        </span>
    );
}

/**
 * The pull request in the header. With a review it says where the review stands and opens the Review tab; without one it
 * says the pull request's own state and leads to GitHub.
 */
export function PullRequestPill({ pullRequest, review, className }: { pullRequest: { number: number; url: string; state?: 'open' | 'merged' | 'closed' }; review: PullRequestReview | null; className: string }) {
    const codeActions = useReviewCodeActions();
    const state = pullRequest.state ?? 'open';
    const status = state !== 'open' || review === null || ['off', 'skipped', 'merged', 'closed'].includes(review.status.key) ? null : review.status;
    const shape = `inline-flex h-8 shrink-0 items-center gap-2 border border-hair bg-panel text-[13px] font-medium text-body hover:bg-panel-2 ${status === null ? 'px-3' : 'pr-1 pl-2.5'} ${className}`;

    if (status !== null && codeActions !== null) {
        return (
            <button type="button" onClick={() => codeActions.openReview({ number: pullRequest.number, repo: review?.pullRequest.repo ?? '' })} className={`${shape} cursor-pointer`} data-testid="thread-header-pr">
                #{pullRequest.number}
                <ReviewStatusChip status={status} testId="thread-header-pr-review" />
            </button>
        );
    }

    return (
        <a href={pullRequest.url} target="_blank" rel="noreferrer" className={shape} data-testid="thread-header-pr">
            {status === null && (state === 'open' ? <span aria-hidden className="size-1.5 shrink-0 rounded-pill bg-ok" /> : <GitPullRequest size={13} aria-hidden className={state === 'merged' ? 'text-merged' : undefined} />)}
            #{pullRequest.number}
            {status === null ? (
                <span className={`inline-flex h-[18px] items-center rounded-pill bg-panel-2 px-2 text-[11.5px] ${state === 'merged' ? 'text-merged' : state === 'closed' ? 'text-muted' : 'text-ok lg:@max-[50rem]:sr-only'}`} data-testid="thread-header-pr-state">
                    {state === 'merged' ? 'Merged' : state === 'closed' ? 'Closed' : 'Open'}
                </span>
            ) : (
                <ReviewStatusChip status={status} testId="thread-header-pr-review" />
            )}
        </a>
    );
}

/**
 * Everything about the thread's one pull request, for the header's menu and the phone's sheet: its facts, the merge and the
 * small actions. While the facts load, what needs none of them is there already.
 */
export function PullRequestDetails({ thread, pullRequest, isRecording, canRecord = true, subThreadId, children }: { thread: ThreadData; pullRequest: { number: number; url: string; state?: 'open' | 'merged' | 'closed' }; isRecording: boolean; canRecord?: boolean; /** The sub-thread that has the pull request, when it is not this thread's own; null when nobody knows which. */ subThreadId?: string | null; /** More lines, before the small actions. */ children?: ReactNode }) {
    const flow = usePullRequestFlow();
    const row = flow.data?.pullRequests.find((candidate) => candidate.number === pullRequest.number) ?? null;
    const entrance = useContentEntrance(row === null);
    const recordWalkthrough = () => {
        flow.setOpenMenu(null);
        requestWalkthrough(thread.id, 'record_walkthrough', false);
    };

    if (row !== null) {
        return <div className={entrance}><SinglePullRequestMenu row={row} canDrive={flow.data?.canDrive ?? false} isRecording={isRecording} isRecordingBlocked={thread.runnerState === 'busy'} onRecordWalkthrough={canRecord ? recordWalkthrough : undefined}>{children}</SinglePullRequestMenu></div>;
    }

    // The server knows the pull requests that this thread can merge. One of a sub-thread in the same repository merges there.
    const isApart = subThreadId !== undefined && flow.data !== null;

    return (
        <>
            {isApart ? (
                <div className="flex flex-col gap-3 px-3.5 pt-3.5 pb-3 text-[12.5px] max-lg:px-5 max-lg:text-[14.5px]" data-testid="pull-request-apart">
                    <div className="tnum font-mono font-medium text-body max-lg:text-[16px]">#{pullRequest.number}</div>
                    <p className="m-0 text-muted">{subThreadId === null ? 'This pull request belongs to a sub-thread. Merge it on GitHub.' : 'This pull request belongs to a sub-thread. Its checks and its merge are there.'}</p>
                    {subThreadId !== null && <Link href={showThread.url(subThreadId)} className="inline-flex h-[30px] items-center justify-center rounded-[6px] border border-hair-strong bg-panel px-3 font-medium text-body no-underline hover:bg-panel-2 max-lg:h-11 max-lg:rounded-[9px] max-lg:text-[15px]" data-testid="open-sub-thread">Open the sub-thread</Link>}
                </div>
            ) : (
            <div className="flex min-h-11 items-center gap-2 px-3.5 py-2 text-[12.5px] text-muted max-lg:px-5 max-lg:text-[14.5px]" role="status" data-testid="pull-request-menu-loading">
                {flow.error !== null ? (
                    <>
                        <span className="flex-1">The details could not be loaded.</span>
                        <ActionButton size="sm" disabled={flow.isLoading} onClick={flow.reload} data-testid="pull-request-menu-retry">
                            {flow.isLoading && <Spinner size={12} />}
                            {flow.isLoading ? 'Trying again…' : 'Try again'}
                        </ActionButton>
                    </>
                ) : (
                    <>
                        <Spinner size={13} />
                        Loading #{pullRequest.number}
                    </>
                )}
            </div>
            )}
            {pullRequest.state !== 'closed' && <ReviewPageLink url={pullRequest.url} label={reviewPageLabel(pullRequest.state ?? 'open')} className="w-full" wrapperClassName="flex px-3.5 pb-3 max-lg:px-5" />}
            {/* The phone's sheet stands on the bottom edge, so it keeps the height it will have. */}
            {flow.error === null && !isApart && (
                <div aria-hidden className="hidden flex-col gap-4 px-5 pt-2 pb-4 max-lg:flex">
                    {['w-2/5', 'w-1/2', 'w-1/3'].map((width) => <Skeleton key={width} className={`h-4 ${width}`} />)}
                    <Skeleton className="h-11 w-full" />
                </div>
            )}
            <div className="border-t border-hair py-1">
                {children}
                {canRecord && (
                    <MenuLine icon={<Video size={14} aria-hidden />} disabled={isRecording || thread.runnerState === 'busy'} onClick={recordWalkthrough} testId="record-walkthrough">
                        {isRecording ? 'Recording walkthrough' : 'Record walkthrough'}
                    </MenuLine>
                )}
                <MenuLine icon={<ExternalLink size={14} aria-hidden />} href={pullRequest.url} testId="open-on-github">
                    Open on GitHub
                </MenuLine>
            </div>
        </>
    );
}

/** The header action once a PR exists: the PR link, and the arrow that opens the menu to merge, draft, record a walkthrough or open it on GitHub. */
export function ViewPullRequestButton({ thread, pullRequest, review = null, isRecording = false, canRecord = true }: { canRecord?: boolean; thread: ThreadData; review?: PullRequestReview | null; pullRequest: { number: number; url: string; state?: 'open' | 'merged' | 'closed' }; isRecording?: boolean }) {
    const flow = usePullRequestFlow();
    const isOpenMenu = flow.openMenu === OWN_MENU;
    const popupRef = useRef<HTMLDivElement>(null);
    const prefetch = () => void prefetchJson(showPullRequests.url(thread.id));

    return (
        <span className="inline-flex" data-testid="view-pull-request-split">
            <PullRequestPill pullRequest={pullRequest} review={review} className="rounded-l-[8px]" />
            <Popover.Root open={isOpenMenu} onOpenChange={(open) => flow.setOpenMenu(open ? OWN_MENU : null)}>
                <Popover.Trigger
                    aria-label="Pull request actions"
                    data-testid="view-pull-request-menu"
                    onPointerEnter={prefetch}
                    onFocus={prefetch}
                    className={`${chevronClass} inline-flex cursor-pointer items-center border border-l-0 border-hair bg-panel text-muted hover:bg-panel-2 hover:text-body aria-expanded:bg-panel-2`}
                >
                    <ChevronDown size={14} aria-hidden />
                </Popover.Trigger>
                <Popover.Portal>
                    <Popover.Positioner side="bottom" align="end" sideOffset={6} className="z-50 outline-none">
                        <Popover.Popup ref={popupRef} initialFocus={(openType) => openType === 'keyboard' || popupRef.current} className="ui-floating w-[20.625rem] max-w-[calc(100vw-24px)] overflow-hidden rounded-[10px] border border-hair-strong bg-panel text-[13px] text-body shadow-overlay outline-none" data-testid="pull-request-popup">
                            <Popover.Title className="sr-only">Pull request #{pullRequest.number}</Popover.Title>
                            <SmoothHeight>
                                <PullRequestDetails thread={thread} pullRequest={pullRequest} isRecording={isRecording} canRecord={canRecord} />
                            </SmoothHeight>
                        </Popover.Popup>
                    </Popover.Positioner>
                </Popover.Portal>
            </Popover.Root>
        </span>
    );
}
