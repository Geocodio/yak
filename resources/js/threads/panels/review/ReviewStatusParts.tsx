import { Button, cn } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { Check, CircleAlert, CircleQuestionMark, CircleX, Clock, Eye, GitBranch, GitCommitHorizontal, GitMerge, GitPullRequestClosed, GitPullRequestDraft, Loader2, Pause, Reply, UserPlus, type LucideIcon } from 'lucide-react';
import { Fragment, useState } from 'react';
import { useNow } from '@/components/threads/board/useNow';
import { usePullRequestFlow } from '@/components/threads/header/merge/PullRequestFlow';
import { clockTime } from '@/components/threads/reviews/reviewWords';
import { show } from '@/routes/threads';
import { once as reviewOnceRoute } from '@/routes/threads/reviews';
import { chipText, failedChecks, fixesOf, reviewStatusText, type KnownCiFix, type ReviewStatus, type ReviewStatusKey } from '@/threads/reviewStatus';
import { dockHashFor } from '@/threads/dock/dockState';
import { AssignReviewer } from './AssignReviewer';
import { useReviewCodeActions } from './reviewFocus';
import { actionOf, fixAnyway, keepFixing, type ReviewView } from './reviewTab';
import { useLoopAction } from './useReviewActions';

type StatusTone = ReviewStatus['tone'];

/** The tint of a surface that says a status, and the colour of its icon. */
export const STATUS_SURFACE: Record<StatusTone, string> = { idle: 'bg-panel-2', work: 'bg-info-soft', you: 'bg-accent-soft', good: 'bg-ok-soft' };
export const STATUS_TEXT: Record<StatusTone, string> = { idle: 'text-muted', work: 'text-info', you: 'text-accent-text', good: 'text-ok' };
export const STATUS_DOT: Record<StatusTone, string> = { idle: 'bg-hair-strong', work: 'bg-info', you: 'bg-accent', good: 'bg-ok' };

const ICONS: Partial<Record<ReviewStatusKey, LucideIcon>> = { merged: GitMerge, closed: GitPullRequestClosed, deep_waiting: Clock, paused: Pause, reply: Reply, unreviewed_commits: GitCommitHorizontal };

const BLOCKER_ICONS: Partial<Record<ReviewStatus['blockers'][number]['kind'], LucideIcon>> = { checks: CircleX, conflict: GitMerge, draft: GitPullRequestDraft, teammate: Clock, approval: UserPlus, behind: GitBranch, checks_running: Clock };

export function StatusIcon({ status, size }: { status: ReviewStatus; size: number }) {
    if (status.tone === 'work' && status.key !== 'deep_waiting') {
        return <Loader2 size={size} aria-hidden className="animate-spin motion-reduce:animate-none" />;
    }

    const isQuestion = status.key === 'needs_you' && status.counts.questions > 0;
    const blocker = status.key === 'reviewed' ? status.blockers[0]?.kind : undefined;
    const Icon = ICONS[status.key] ?? (blocker === undefined ? undefined : BLOCKER_ICONS[blocker]) ?? (isQuestion ? CircleQuestionMark : status.tone === 'you' ? CircleAlert : status.tone === 'good' ? Check : Eye);

    return <Icon size={size} aria-hidden />;
}

/** The title and the detail of a status, in the person's own time zone. */
export function statusWords(status: ReviewStatus): { title: string; detail: string | null } {
    return reviewStatusText(status, clockTime);
}

const CHECK_LINK = 'rounded-chip underline underline-offset-2 hover:text-body focus-visible:outline-2 focus-visible:outline-accent';

/** The fix of a check in a sentence, as a link where the person can open it. */
function FixLink({ fix }: { fix: KnownCiFix }) {
    const name = fix.number === null ? 'another thread' : `#${fix.number}`;

    return fix.url === null ? name : <a href={fix.url} {...(fix.number === null ? {} : { target: '_blank', rel: 'noreferrer' })} className={CHECK_LINK}>{name}</a>;
}

/** Names the failed checks; each opens its page on GitHub, where its log is. A check that Yak fixes in another thread says where. */
export function FailedChecks({ view, testId }: { view: ReviewView; testId: string }) {
    const { status } = view;
    const fixes = fixesOf(status);
    const isOneFix = fixes?.length === 1;
    const covered = isOneFix ? [] : status.blockers.filter(({ kind, fix }) => kind === 'checks' && fix !== undefined);
    const { shown, more } = failedChecks({ blockers: status.blockers.filter((blocker) => !covered.includes(blocker)) });

    if (isOneFix && fixes[0].state === 'merged') {
        return <p className="m-0 text-[12.5px] leading-[18px] text-muted" data-testid={testId}>{fixes[0].number === null ? 'The fix' : `#${fixes[0].number}`} merged, so CI runs again with the fix</p>;
    }

    const links = more === 0 ? shown : [...shown, { name: `${more} more`, url: `${view.review.pullRequest.url}/checks` }];

    return links.length === 0 && covered.length === 0 ? null : (
        <p className="m-0 text-[12.5px] leading-[18px] break-words text-muted" data-testid={testId}>
            {links.map(({ name, url }, index) => (
                <Fragment key={index}>
                    {index === 0 ? '' : index === links.length - 1 ? ' and ' : ', '}
                    <a href={url} target="_blank" rel="noreferrer" className={CHECK_LINK}>{name}</a>
                </Fragment>
            ))}
            {isOneFix && <> {links.length === 1 ? 'fails' : 'fail'} on other branches too.{fixes[0].isAwaited && ' Yak updates this branch when the fix merges.'}</>}
            {covered.map(({ name, url, fix }) => fix !== undefined && (
                <span key={name} className="block"><a href={url} target="_blank" rel="noreferrer" className={CHECK_LINK}>{name}</a> {fix.number === null ? 'is being fixed in' : 'is already fixed in'} <FixLink fix={fix} /></span>
            ))}
        </p>
    );
}

/** The status of a review on the header's pull request button. A dot says that a question is open while Yak works. A tight header keeps the icon and leaves the room to the title. */
export function ReviewStatusChip({ status, testId, className }: { status: ReviewStatus; testId: string; className?: string }) {
    return (
        <span className={cn('inline-flex h-[22px] items-center gap-1.5 rounded-pill px-2 text-[12px] lg:@max-[62rem]:px-1 font-medium whitespace-nowrap', STATUS_SURFACE[status.tone], status.key === 'merged' ? 'text-merged' : STATUS_TEXT[status.tone], className)} title={statusWords(status).title} data-testid={testId} data-tone={status.tone}>
            <StatusIcon status={status} size={13} />
            <span className={status.tone === 'idle' ? 'lg:@max-[70rem]:sr-only' : 'lg:@max-[62rem]:sr-only'}>{/* The header has no room for the whole title: a longer one puts its names on a second row. */ status.key === 'reviewing' ? 'Checking' : chipText(status)}</span>
            {status.tone === 'work' && status.hasOpenQuestion && <span role="img" aria-label="A question is open" className="size-2 rounded-pill bg-accent" />}
        </span>
    );
}

/** Opens the Review tab of another thread. */
export function visitReviewOf(threadId: string): void {
    router.visit(`${show.url(threadId)}${dockHashFor('review')}`);
}

/** Beside an open question: lets Yak go on with the items it stopped at. */
export function KeepFixingButton({ threadId, view, variant, onRefusal, testId, className }: { threadId: string; view: ReviewView; variant: 'secondary' | 'tertiary'; onRefusal: (reason: string | null) => void; testId: string; className?: string }) {
    const loop = useLoopAction(threadId);
    const action = view.status.counts.questions > 0 ? keepFixing(view) : null;

    return action === null ? null : (
        <Button
            variant={variant}
            className={className}
            pending={loop.isPending}
            onClick={() => {
                onRefusal(null);
                void loop.start({ number: view.review.pullRequest.number, repo: view.review.pullRequest.repo }, action.action).then(onRefusal);
            }}
            data-testid={testId}
        >
            {action.label}
        </Button>
    );
}

/** Beside the button that opens the fix in another thread: lets Yak fix the failed checks here all the same. */
export function FixAnywayButton({ view, testId, className }: { view: ReviewView; testId: string; className?: string }) {
    const flow = usePullRequestFlow();
    const action = fixAnyway(view);
    const { rowId, pullRequest } = view.review;

    if (action === null || rowId === null) {
        return null;
    }

    const target = { rowId, number: pullRequest.number, headSha: pullRequest.headSha };

    return <Button variant="tertiary" className={className} pending={flow.isAsked(target)} onClick={() => flow.askToFix(target)} data-testid={testId}>{action.label}</Button>;
}

/**
 * The one button of a status, the same on the bar and in the Review tab. A press shows at once that it was taken, and a
 * refusal hands its reason to `onRefusal`.
 */
export function StatusButton({ threadId, view, isPrimary, onSelect, onRefusal, testId, className, mergeLabel }: { threadId: string; view: ReviewView; isPrimary: boolean; onSelect: (key: string) => void; onRefusal: (reason: string | null) => void; testId: string; className?: string; /** A short label where the button has little room; its full name stays for a screen reader. */ mergeLabel?: string }) {
    const now = useNow(view.status.key === 'paused');
    const loop = useLoopAction(threadId);
    const flow = usePullRequestFlow();
    const codeActions = useReviewCodeActions();
    const [isPosting, setIsPosting] = useState(false);
    const action = actionOf(view, now);
    const pullRequest = { number: view.review.pullRequest.number, repo: view.review.pullRequest.repo };
    const common = { variant: isPrimary && view.status.tone !== 'work' ? ('primary' as const) : ('secondary' as const), className, 'data-testid': testId };

    const { review } = view;
    const target = review.rowId === null ? null : { rowId: review.rowId, number: review.pullRequest.number, headSha: review.pullRequest.headSha };

    switch (action?.kind) {
        case 'assign':
            return <AssignReviewer view={view} place={testId} label={action.label} variant={isPrimary && view.status.tone === 'you' ? 'primary' : 'secondary'} className={className} />;
        case 'ask_to_fix':
            return target === null ? null : <Button {...common} pending={flow.isAsked(target)} onClick={() => flow.askToFix(target)}>{action.label}</Button>;
        case 'open_fix':
            return <Button {...common} onClick={() => (action.isPullRequest ? window.open(action.url, '_blank', 'noopener') : router.visit(action.url))}>{action.label}</Button>;
        case 'change':
            return target === null ? null : <Button {...common} pending={flow.isChanging({ rowId: target.rowId, actionRuns: [] }, action.action)} onClick={() => flow.change(target, action.action)}>{action.label}</Button>;
        case 'github':
            return <Button {...common} onClick={() => window.open(review.pullRequest.url, '_blank', 'noopener')}>Open on GitHub</Button>;
        case 'select':
            return <Button {...common} onClick={() => onSelect(action.select)}>{action.label}</Button>;
        case 'thread':
            return <Button {...common} onClick={() => visitReviewOf(action.threadId)}>{action.label}</Button>;
        case 'loop':
            return (
                <Button
                    {...common}
                    disabled={action.isDisabled}
                    pending={loop.isPending}
                    onClick={() => {
                        onRefusal(null);
                        void loop.start(pullRequest, action.action).then(onRefusal);
                    }}
                >
                    {action.label}
                </Button>
            );
        case 'once':
            return (
                <Button
                    {...common}
                    pending={isPosting || view.review.reviewOnce?.status === 'pending'}
                    onClick={() => {
                        setIsPosting(true);
                        router.post(reviewOnceRoute.url([threadId, pullRequest.number]), { repo: pullRequest.repo }, { preserveScroll: true, onFinish: () => setIsPosting(false) });
                    }}
                >
                    Check now
                </Button>
            );
        case 'merge': {
            const menuId = codeActions?.mergeMenuId ?? null;
            const style = isPrimary ? 'border-ok bg-ok text-accent-ink hover:opacity-90' : 'border-hair-strong bg-panel text-body hover:bg-panel-2';
            const shape = cn('inline-flex h-8 cursor-pointer items-center justify-center rounded-control border px-3 text-[13px] font-medium whitespace-nowrap focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent', style, className);

            return menuId === null ? (
                <a href={view.review.pullRequest.url} target="_blank" rel="noreferrer" className={shape} data-testid={testId} title={mergeLabel === undefined ? undefined : 'Merge on GitHub'} aria-label={mergeLabel === undefined ? undefined : 'Merge on GitHub'}>{mergeLabel ?? 'Merge on GitHub'}</a>
            ) : (
                <button type="button" onClick={() => flow.setOpenMenu(menuId)} className={shape} data-testid={testId}>Merge</button>
            );
        }
        default:
            return null;
    }
}
