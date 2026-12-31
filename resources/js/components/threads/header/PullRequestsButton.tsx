import { Popover } from '@base-ui/react/popover';
import { Button, Kbd, cn, toast } from '@geocodio/console-ui';
import { Link, router } from '@inertiajs/react';
import { ChevronDown, ChevronRight, Copy, ExternalLink, GitMerge, GitPullRequest, ListChecks } from 'lucide-react';
import { useRef, useState, type ElementType, type ReactNode } from 'react';
import { SmoothHeight } from '@/components/SmoothHeight';
import { keycapsFor } from '@/commandPalette/shortcuts';
import { isMacPlatform } from '@/commandPalette/platform';
import { isPullRequestLive, openPullRequests, pullRequestLabel, pullRequestStatusText, pullRequestSummary } from '@/lib/pullRequests';
import { FAMILY_MENU } from '@/components/threads/header/pullRequestFamily';
import { StateIcon } from '@/components/threads/board/StateIcon';
import { readableName } from '@/components/threads/conversation/stackLine';
import { show } from '@/routes/threads';
import { show as showPullRequests } from '@/routes/threads/pull-requests';
import { address as addressReview } from '@/routes/threads/reviews';
import { prefetchJson } from '@/threads/panels/useJson';
import { usePullRequestFlow } from '@/components/threads/header/merge/PullRequestFlow';
import { MenuLine, SeveralPullRequestsList } from '@/components/threads/header/merge/PullRequestMenu';
import { ReviewPageLink } from '@/components/threads/header/merge/ReviewPageLink';
import type { BoardRow, PullRequestLink } from '@/types/redesign';
import { ReviewStatusChip } from '@/threads/panels/review/ReviewStatusParts';
import type { ReviewStatus } from '@/threads/reviewStatus';
import type { ReviewAddress } from '@/types/reviews';

const DOT_CLASS: Record<PullRequestLink['state'], string> = {
    open: 'bg-ok',
    draft: 'border border-idle',
    merged: 'bg-merged',
    closed: 'bg-faint',
};

function StateDot({ pullRequest }: { pullRequest: PullRequestLink }) {
    const checks = isPullRequestLive(pullRequest) ? pullRequest.ciStatus : 'none';

    return <span aria-hidden className={cn('inline-block size-2 shrink-0 rounded-pill', checks === 'failing' || checks === 'no_answer' ? 'bg-fail' : checks === 'pending' ? 'bg-info' : DOT_CLASS[pullRequest.state])} />;
}

const SUB_THREAD_LINE = 'flex items-center gap-2 rounded-control px-2 py-1.5';

function SubThreadLine({ row }: { row: Pick<BoardRow, 'name' | 'state' | 'stateText'> }) {
    return (
        <>
            <StateIcon state={row.state} size={14} />
            <span className="min-w-0 flex-1 truncate">{readableName(row.name)}</span>
            <span className="max-w-[45%] shrink-0 truncate text-[12px] text-muted">{row.stateText}</span>
        </>
    );
}

/** One pull request of the family in words, with the way to GitHub or, for one that merges elsewhere, to its sub-thread. */
function PullRequestLinkLine({ pullRequest, href, isThread = false, position, showRepository, note = '' }: { pullRequest: PullRequestLink; href: string; isThread?: boolean; position?: number; showRepository: boolean; note?: string }) {
    const className = 'grid grid-cols-[1.25rem_minmax(0,1fr)_auto] items-center gap-x-2 rounded-control px-2 py-1.5 text-body no-underline hover:bg-panel-2 max-lg:min-h-11';
    const testId = `pull-request-line-${pullRequest.number}`;
    const content = (
        <>
            {position === undefined ? <span /> : <span className="tnum text-[12px] text-faint" aria-label={`Number ${position} in merge order`}>{position}</span>}
            <span className="min-w-0">
                <span className="flex items-center gap-1.5">
                    <StateDot pullRequest={pullRequest} />
                    <span className="tnum truncate font-mono text-[12.5px] max-lg:text-[14px]">{pullRequestLabel(pullRequest, showRepository)}</span>
                </span>
                <span className="block truncate pl-3.5 text-[12px] text-muted max-lg:text-[13px]">{pullRequestStatusText(pullRequest)}{note}</span>
            </span>
            {isThread ? <ChevronRight size={13} aria-hidden className="text-faint" /> : <ExternalLink size={13} aria-hidden className="text-faint" />}
        </>
    );

    return (
        <li className="flex items-center gap-1 [&>:first-child]:min-w-0 [&>:first-child]:flex-1">
            {isThread ? <Link href={href} className={className} data-testid={testId}>{content}</Link> : <a href={href} target="_blank" rel="noreferrer" className={className} data-testid={testId}>{content}</a>}
            {pullRequest.state !== 'closed' && <ReviewPageLink url={pullRequest.url} label="Review" size="sm" className="max-lg:h-11" />}
        </li>
    );
}

type DetailsProps = { pullRequests: PullRequestLink[]; /** The sub-thread that a pull request belongs to. */ threadIdOf: (url: string) => string | null; /** Addressing review feedback. */ address?: ReviewAddress; withoutPullRequest: Pick<BoardRow, 'key' | 'threadId' | 'name' | 'state' | 'stateText'>[]; /** What draws the heading, which names the popover or the sheet around this. */ Title: ElementType<{ className?: string; children?: ReactNode }> };

/** The list of a family's pull requests in merge order with their actions, for the header's popover and the phone's sheet. */
export function PullRequestsDetails({ pullRequests, threadIdOf, withoutPullRequest, address, Title }: DetailsProps) {
    const flow = usePullRequestFlow();
    const [isBlocked, setIsBlocked] = useState(false);
    const data = flow.data;
    // The server merges the pull requests of one set together. A sub-thread that works in the same repository is not in it, so
    // the set can also be empty.
    const richRows = data !== null && (data.pullRequests.length > 0 || pullRequests.some(({ url }) => threadIdOf(url) !== null)) ? data.pullRequests : null;
    const apart = richRows === null ? [] : pullRequests.filter((pullRequest) => !richRows.some((row) => row.url === pullRequest.url));
    const liveCount = pullRequests.filter(isPullRequestLive).length;
    const repositories = new Set(pullRequests.map((pullRequest) => pullRequest.repo));
    const firstLiveUrl = pullRequests.find(isPullRequestLive)?.url ?? null;
    const total = pullRequests.length;
    const isAllMerged = withoutPullRequest.length === 0 && pullRequests.every((pullRequest) => pullRequest.state === 'merged');

    const addressable = (address?.pullRequests ?? []).filter((entry) => entry.canAddress).reduce((sum, entry) => sum + entry.openItems, 0);

    const openAll = () => {
        const { blocked } = openPullRequests(pullRequests);
        setIsBlocked(blocked > 0);
    };
    const copyLinks = () => {
        navigator.clipboard.writeText(pullRequests.map((pullRequest) => pullRequest.url).join('\n')).then(
            () => toast.success('Copied the pull request links'),
            () => toast.error('Could not copy the links.'),
        );
    };

    return (
        <>
            <div className="flex items-baseline gap-2 px-3.5 max-lg:px-5 pb-2 pt-3">
                <Title className="m-0 text-[13px] font-semibold" data-testid="pull-requests-heading">
                    {richRows !== null ? (isAllMerged ? 'All pull requests are merged' : `${total} ${total === 1 ? 'pull request' : 'pull requests'}`) : isAllMerged ? 'All pull requests are merged' : `${liveCount} of ${total} ${total === 1 ? 'pull request' : 'pull requests'} open`}
                </Title>
                {richRows?.length !== 0 && <span className="ml-auto text-[11px] font-medium text-muted">In merge order</span>}
            </div>
            {richRows !== null ? richRows.length > 0 && (
                <SeveralPullRequestsList rows={richRows} canDrive={data?.canDrive ?? false} showRepository={repositories.size > 1} />
            ) : (
            <ol className="m-0 flex list-none flex-col px-1.5 pb-1.5">
                {pullRequests.map((pullRequest, index) => (
                    <PullRequestLinkLine key={pullRequest.url} pullRequest={pullRequest} href={pullRequest.url} position={index + 1} showRepository={repositories.size > 1} note={pullRequest.url === firstLiveUrl && liveCount > 1 ? ' · merge this one first' : ''} />
                ))}
            </ol>
            )}
            {apart.length > 0 && (
                <div className="border-t border-hair px-1.5 pb-1.5 pt-2.5 max-lg:px-3" data-testid="pull-requests-apart">
                    <p className="m-0 px-2 pb-1 text-[12px] text-muted max-lg:text-[13px]">Each of these merges in its own sub-thread</p>
                    <ul className="m-0 flex list-none flex-col p-0">
                        {apart.map((pullRequest) => {
                            const threadId = threadIdOf(pullRequest.url);

                            return <PullRequestLinkLine key={pullRequest.url} pullRequest={pullRequest} href={threadId === null ? pullRequest.url : show.url(threadId)} isThread={threadId !== null} showRepository={repositories.size > 1} />;
                        })}
                    </ul>
                </div>
            )}
            {withoutPullRequest.length > 0 && (
                <div className="border-t border-hair px-1.5 pb-1.5 pt-2.5" data-testid="without-pull-request">
                    <p className="m-0 px-2 pb-1 text-[12px] text-muted">Sub-threads without their own pull request</p>
                    <ul className="m-0 flex list-none flex-col p-0">
                        {withoutPullRequest.map((row) => (
                            <li key={row.key}>
                                {row.threadId === null ? (
                                    <span className={SUB_THREAD_LINE}>
                                        <SubThreadLine row={row} />
                                    </span>
                                ) : (
                                    <Link href={show.url(row.threadId)} className={cn(SUB_THREAD_LINE, 'text-body no-underline hover:bg-panel-2')} data-testid={`without-pull-request-${row.threadId}`}>
                                        <SubThreadLine row={row} />
                                        <ChevronRight size={13} aria-hidden className="shrink-0 text-faint" />
                                    </Link>
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {addressable > 0 && address?.isAddressing === false && (
                <div className="border-t border-hair py-1">
                    <MenuLine
                        icon={<ListChecks size={14} aria-hidden />}
                        onClick={() => {
                            flow.setOpenMenu(null);
                            router.post(addressReview.url(flow.thread.id), {}, { preserveScroll: true });
                        }}
                        testId="address-review-feedback"
                        trailing={<span className="tnum text-[11.5px] text-muted">{addressable} {addressable === 1 ? 'item' : 'items'}</span>}
                    >
                        Address feedback
                    </MenuLine>
                </div>
            )}
            {isBlocked ? (
                <p className="m-0 border-t border-hair px-3.5 max-lg:px-5 py-2 text-[12px] text-warn" role="status" data-testid="pull-requests-blocked">
                    Your browser blocked some tabs. Allow pop-ups for Yak and press the button again, or open the links one by one.
                </p>
            ) : null}
            {richRows !== null ? (
                <div className="border-t border-hair py-1">
                    {liveCount > 0 && (
                        <MenuLine icon={<ExternalLink size={14} aria-hidden />} onClick={openAll} testId="open-all-pull-requests" trailing={<span className="max-lg:hidden"><Kbd keys={keycapsFor('openAllPullRequests', isMacPlatform())} /></span>}>
                            {liveCount === 1 ? 'Open on GitHub' : `Open all ${liveCount} in GitHub`}
                        </MenuLine>
                    )}
                    <MenuLine icon={<Copy size={14} aria-hidden />} onClick={copyLinks} testId="copy-pull-request-links">
                        Copy links
                    </MenuLine>
                </div>
            ) : (
            <div className="flex flex-wrap items-center gap-2 border-t border-hair px-3.5 max-lg:px-5 py-2.5">
                {liveCount > 0 && (
                    <Button variant="primary" icon={<ExternalLink size={13} />} onClick={openAll} data-testid="open-all-pull-requests">
                        {liveCount === 1 ? 'Open in GitHub' : `Open all ${liveCount} in GitHub`}
                    </Button>
                )}
                <Button variant="secondary" icon={<Copy size={13} />} onClick={copyLinks} data-testid="copy-pull-request-links">
                    Copy links
                </Button>
                {liveCount > 0 && (
                    <span className="ml-auto hidden items-center gap-1 text-[12px] text-muted lg:inline-flex">
                        <span className="sr-only">Shortcut</span>
                        <Kbd keys={keycapsFor('openAllPullRequests', isMacPlatform())} />
                    </span>
                )}
            </div>
            )}
        </>
    );
}

/**
 * The header button of a family with several pull requests: the count, one dot for each, and a list in merge order
 * with one button that opens every live pull request. A dot never carries the state alone; the list says it in words.
 * `withoutPullRequest` are the sub-threads still at work that have no pull request of their own. The list names each with its state, so nobody has to guess what is missing.
 */
export function PullRequestsButton({ pullRequests, withoutPullRequest = [], review = null, address, threadIdOf, className, testId = FAMILY_MENU }: { pullRequests: PullRequestLink[]; threadIdOf: DetailsProps['threadIdOf']; /** Addressing review feedback. */ address?: ReviewAddress; /** The review that needs the person most. */ review?: ReviewStatus | null; withoutPullRequest?: Pick<BoardRow, 'key' | 'threadId' | 'name' | 'state' | 'stateText'>[]; className?: string; testId?: string }) {
    const flow = usePullRequestFlow();
    const isOpenMenu = flow.openMenu === testId;
    const popupRef = useRef<HTMLDivElement>(null);

    const total = pullRequests.length;
    const isAllMerged = withoutPullRequest.length === 0 && pullRequests.every((pullRequest) => pullRequest.state === 'merged');
    const count = isAllMerged ? `${total} merged` : total === 1 ? '1 pull request' : `${total} pull requests`;
    const [number, noun] = count.split(/ (?=pull requests?$)/);
    const Icon = isAllMerged ? GitMerge : GitPullRequest;

    return (
        <Popover.Root
            open={isOpenMenu}
            onOpenChange={(open) => flow.setOpenMenu(open ? testId : null)}
        >
            <Popover.Trigger
                onPointerEnter={() => void prefetchJson(showPullRequests.url(flow.thread.id))}
                onFocus={() => void prefetchJson(showPullRequests.url(flow.thread.id))}
                aria-label={`${count}${isAllMerged ? '' : `, ${pullRequestSummary(pullRequests)}`}. Show the list`}
                data-testid={testId}
                className={cn('inline-flex h-8 shrink-0 cursor-pointer items-center gap-2 lg:@max-[62rem]:gap-1.5 rounded-[8px] border border-hair bg-panel px-3 lg:@max-[62rem]:px-2 text-[13px] font-medium text-body transition-colors duration-150 hover:bg-panel-2 motion-reduce:transition-none', className)}
            >
                <Icon size={13} aria-hidden />
                <span className="tnum whitespace-nowrap">
                    {number}
                    {/* A narrow header keeps its room for the title. */}
                    {noun !== undefined && <span className="sm:@max-[50rem]:hidden"> {noun}</span>}
                </span>
                <span className="inline-flex items-center gap-1" aria-hidden>
                    {/* In a narrow header the first dots stand for all, so the button stays on the row of the views. */}
                    {pullRequests.slice(0, 8).map((pullRequest, index) => (
                        <span key={pullRequest.url} className={cn('inline-flex', index >= 4 && 'lg:@max-[38rem]:hidden')}><StateDot pullRequest={pullRequest} /></span>
                    ))}
                </span>
                {review !== null && <ReviewStatusChip status={review} testId={`${testId}-review`} className={cn(['not_reviewed', 'off', 'skipped'].includes(review.key) && 'lg:@max-[62rem]:hidden')} />}
                <ChevronDown size={13} aria-hidden className="text-muted" />
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Positioner side="bottom" align="end" sideOffset={6} className="z-50 outline-none">
                    <Popover.Popup ref={popupRef} initialFocus={(openType) => openType === 'keyboard' || popupRef.current} className="ui-floating w-[26rem] max-w-[calc(100vw-24px)] overflow-hidden rounded-[10px] border border-hair-strong bg-panel text-[13px] text-body shadow-overlay outline-none" data-testid="thread-header-pull-requests-popup">
                        <SmoothHeight>
                            <PullRequestsDetails pullRequests={pullRequests} threadIdOf={threadIdOf} withoutPullRequest={withoutPullRequest} address={address} Title={Popover.Title} />
                        </SmoothHeight>
                    </Popover.Popup>
                </Popover.Positioner>
            </Popover.Portal>
        </Popover.Root>
    );
}
