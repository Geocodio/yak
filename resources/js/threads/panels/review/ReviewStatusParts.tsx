import { Button, cn } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { Check, CircleAlert, CircleQuestionMark, Clock, Eye, GitCommitHorizontal, GitMerge, GitPullRequestClosed, Loader2, Pause, Reply, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { useNow } from '@/components/threads/board/useNow';
import { usePullRequestFlow } from '@/components/threads/header/merge/PullRequestFlow';
import { clockTime } from '@/components/threads/reviews/reviewWords';
import { once as reviewOnceRoute } from '@/routes/threads/reviews';
import { reviewStatusText, type ReviewStatus, type ReviewStatusKey } from '@/threads/reviewStatus';
import { useReviewCodeActions } from './reviewFocus';
import { actionOf, type ReviewView } from './reviewTab';
import { useLoopAction } from './useReviewActions';

type StatusTone = ReviewStatus['tone'];

/** The tint of a surface that says a status, and the colour of its icon. */
export const STATUS_SURFACE: Record<StatusTone, string> = { idle: 'bg-panel-2', work: 'bg-info-soft', you: 'bg-accent-soft', good: 'bg-ok-soft' };
export const STATUS_TEXT: Record<StatusTone, string> = { idle: 'text-muted', work: 'text-info', you: 'text-accent-text', good: 'text-ok' };
export const STATUS_DOT: Record<StatusTone, string> = { idle: 'bg-hair-strong', work: 'bg-info', you: 'bg-accent', good: 'bg-ok' };

const ICONS: Partial<Record<ReviewStatusKey, LucideIcon>> = { merged: GitMerge, closed: GitPullRequestClosed, deep_waiting: Clock, paused: Pause, reply: Reply, unreviewed_commits: GitCommitHorizontal };

export function StatusIcon({ status, size }: { status: ReviewStatus; size: number }) {
    if (status.tone === 'work' && status.key !== 'deep_waiting') {
        return <Loader2 size={size} aria-hidden className="animate-spin motion-reduce:animate-none" />;
    }

    const isQuestion = status.key === 'needs_you' && status.counts.questions > 0;
    const Icon = ICONS[status.key] ?? (isQuestion ? CircleQuestionMark : status.tone === 'you' ? CircleAlert : status.tone === 'good' ? Check : Eye);

    return <Icon size={size} aria-hidden />;
}

/** The title and the detail of a status, in the person's own time zone. */
export function statusWords(status: ReviewStatus): { title: string; detail: string | null } {
    return reviewStatusText(status, clockTime);
}

/** The status of a review on the header's pull request button. A dot says that a question is open while Yak works. A tight header keeps the icon and leaves the room to the title. */
export function ReviewStatusChip({ status, testId, className }: { status: ReviewStatus; testId: string; className?: string }) {
    return (
        <span className={cn('inline-flex h-[22px] items-center gap-1.5 rounded-pill px-2 text-[12px] lg:@max-[62rem]:px-1 font-medium whitespace-nowrap', STATUS_SURFACE[status.tone], status.key === 'merged' ? 'text-merged' : STATUS_TEXT[status.tone], className)} title={statusWords(status).title} data-testid={testId} data-tone={status.tone}>
            <StatusIcon status={status} size={13} />
            <span className={status.tone === 'idle' ? 'lg:@max-[70rem]:sr-only' : 'lg:@max-[62rem]:sr-only'}>{statusWords(status).title}</span>
            {status.tone === 'work' && status.hasOpenQuestion && <span role="img" aria-label="A question is open" className="size-2 rounded-pill bg-accent" />}
        </span>
    );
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

    switch (action?.kind) {
        case 'select':
            return <Button {...common} onClick={() => onSelect(action.select)}>{action.label}</Button>;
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
                    Review now
                </Button>
            );
        case 'merge': {
            const menuId = codeActions?.mergeMenuId ?? null;
            const style = isPrimary ? 'border-ok bg-ok text-accent-ink hover:opacity-90' : 'border-hair-strong bg-panel text-body hover:bg-panel-2';
            const shape = cn('inline-flex h-8 cursor-pointer items-center justify-center rounded-control border px-3 text-[13px] font-medium whitespace-nowrap focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent', style, className);

            return menuId === null ? (
                <a href={view.review.pullRequest.url} target="_blank" rel="noreferrer" className={shape} data-testid={testId} aria-label={mergeLabel === undefined ? undefined : 'Merge on GitHub'}>{mergeLabel ?? 'Merge on GitHub'}</a>
            ) : (
                <button type="button" onClick={() => flow.setOpenMenu(menuId)} className={shape} data-testid={testId}>Merge</button>
            );
        }
        default:
            return null;
    }
}
