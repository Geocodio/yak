import { Sheet, cn } from '@geocodio/console-ui';
import { ChevronDown, GitMerge, GitPullRequest, ScanSearch } from 'lucide-react';
import { useEffect, type ComponentProps } from 'react';
import { PullRequestsDetails } from '@/components/threads/header/PullRequestsButton';
import { usePullRequestFlow } from '@/components/threads/header/merge/PullRequestFlow';
import { MenuLine } from '@/components/threads/header/merge/PullRequestMenu';
import { Spinner } from '@/components/threads/header/merge/ui';
import { show as showPullRequests } from '@/routes/threads/pull-requests';
import { PullRequestDetails } from '@/threads/panels/changes/OpenPullRequestButton';
import { useReviewCodeActions } from '@/threads/panels/review/reviewFocus';
import { prefetchJson } from '@/threads/panels/useJson';
import { pullRequestsWords, pullRequestWords, type PullRequestWords } from '@/threads/phonePullRequest';
import type { ReviewStatus } from '@/threads/reviewStatus';
import type { BoardRow, PullRequestLink } from '@/types/redesign';
import type { PullRequestReview, ReviewAddress } from '@/types/reviews';
import type { ThreadData } from '@/types/threads';

/** The menu of this row, for whoever else opens it, such as Merge in the Review tab. */
export const PHONE_PULL_REQUEST_MENU = 'phone-pull-request';

const TONE: Record<PullRequestWords['tone'], string> = { ok: 'text-ok', warn: 'text-warn', fail: 'text-fail', info: 'text-info', accent: 'text-accent-text', merged: 'text-merged', muted: 'text-muted' };

type Props = {
    thread: ThreadData;
    /** Whether the person can ask this thread for a walkthrough of the pull request. */
    canRecord: boolean;
    isRecording: boolean;
    pullRequest: { number: number; url: string; state: 'open' | 'merged' | 'closed' } | null;
    review: PullRequestReview | null;
    /** The sub-thread that has the pull request, when it is not this thread's own; null when nobody knows which. */
    subThreadId?: string | null;
    /** Every pull request of the family, when the header speaks for more than one piece of work. */
    family: { pullRequests: PullRequestLink[]; threadIdOf: (url: string) => string | null; withoutPullRequest: Pick<BoardRow, 'key' | 'threadId' | 'name' | 'state' | 'stateText'>[]; address?: ReviewAddress; /** The review that needs the person most. */ review: ReviewStatus | null } | null;
    /** The link of the one pull request, which knows its checks. */
    link: PullRequestLink | null;
};

/** The heading of a sheet is its accessible name; this one is only what the eye reads. */
function Heading({ className, ...rest }: ComponentProps<'h2'>) {
    return <h2 {...rest} className={cn(className, 'text-[16px]')} />;
}

/**
 * Below `lg`: how the pull request is doing, in one line under the title, and a sheet with its facts, its merge and its
 * actions after a tap. The desktop header has the same content in a popover.
 */
export function PhonePullRequestRow({ thread, canRecord, isRecording, pullRequest, review, subThreadId, family, link }: Props) {
    const flow = usePullRequestFlow();
    const codeActions = useReviewCodeActions();
    const { openMenu, setOpenMenu } = flow;
    const isOpen = openMenu === PHONE_PULL_REQUEST_MENU;
    const rows = (flow.isLive ? flow.data?.pullRequests : null) ?? [];
    const row = rows.find((candidate) => candidate.number === pullRequest?.number) ?? null;

    // The row goes away when the phone unfolds to the desktop layout; its open sheet goes with it for good.
    useEffect(() => () => setOpenMenu(null), [setOpenMenu]);

    if (family === null && pullRequest === null) {
        return null;
    }

    const words = family !== null
        ? pullRequestsWords(family.pullRequests, { isMerging: (flow.isLive && flow.isMergingAll) || rows.some(flow.isMerging), isMoreComing: family.withoutPullRequest.length > 0, review: family.review })
        : pullRequestWords(link ?? { state: pullRequest!.state, ciStatus: 'none' }, { review: review?.status ?? null, isMerging: row !== null && flow.isMerging(row), isMergeable: row?.merge.isMergeable === true });
    const count = family?.pullRequests.length ?? 0;
    const name = family === null ? `#${pullRequest!.number}` : `${count} ${count === 1 ? 'pull request' : 'pull requests'}`;
    const Icon = words.tone === 'merged' ? GitMerge : GitPullRequest;
    const prefetch = () => void prefetchJson(showPullRequests.url(thread.id));

    return (
        <>
            {/* The header leaves room for the navigation button at its left; the row takes the whole width under it. */}
            <button
                type="button"
                aria-haspopup="dialog"
                aria-expanded={isOpen}
                aria-label={`${family === null ? `Pull request ${name}` : name}: ${words.text}. Show the details`}
                onPointerDown={prefetch}
                onFocus={prefetch}
                onClick={() => setOpenMenu(PHONE_PULL_REQUEST_MENU)}
                data-testid="phone-pull-request"
                className="mt-2 -ml-8 flex h-11 w-[calc(100%+2rem)] cursor-pointer items-center gap-2 rounded-[10px] border border-hair bg-panel px-3 text-left text-[14px] font-medium text-body [-webkit-tap-highlight-color:transparent] hover:bg-panel-2 aria-expanded:bg-panel-2 sm:-ml-7 sm:w-[calc(100%+1.75rem)] lg:hidden"
            >
                <span className={cn('grid size-[18px] shrink-0 place-items-center', TONE[words.tone])}>
                    {words.isWorking ? <Spinner size={15} /> : <Icon size={16} aria-hidden />}
                </span>
                <span className={cn('shrink-0', family === null && 'tnum font-mono text-[13.5px]')}>{name}</span>
                <span className={cn('min-w-0 flex-1 truncate', TONE[words.tone])} data-testid="phone-pull-request-state">{words.text}</span>
                <ChevronDown size={16} aria-hidden className="shrink-0 text-muted" />
            </button>
            <Sheet
                open={isOpen}
                onOpenChange={(open) => setOpenMenu(open ? PHONE_PULL_REQUEST_MENU : null)}
                side="bottom"
                title={family === null ? `Pull request ${name}` : name}
                hideTitle
                className="max-h-[85dvh] rounded-t-[18px] px-0 pt-2 sm:max-w-[32rem] sm:border-x"
                data-testid="phone-pull-request-sheet"
            >
                <div className="min-h-0 overflow-y-auto overscroll-contain pb-[max(0.75rem,env(safe-area-inset-bottom))]">
                    {family !== null ? (
                        <PullRequestsDetails pullRequests={family.pullRequests} threadIdOf={family.threadIdOf} withoutPullRequest={family.withoutPullRequest} address={family.address} Title={Heading} />
                    ) : (
                        <PullRequestDetails thread={thread} pullRequest={pullRequest!} isRecording={isRecording} canRecord={canRecord} subThreadId={subThreadId}>
                            {review !== null && codeActions !== null && (
                                <MenuLine
                                    icon={<ScanSearch size={14} aria-hidden />}
                                    onClick={() => {
                                        setOpenMenu(null);
                                        codeActions.openReview({ number: review.pullRequest.number, repo: review.pullRequest.repo });
                                    }}
                                    testId="see-review"
                                >
                                    See the review
                                </MenuLine>
                            )}
                        </PullRequestDetails>
                    )}
                </div>
            </Sheet>
        </>
    );
}
