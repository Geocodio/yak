import { cn } from '@geocodio/console-ui';
import { GitMerge, GitPullRequest, GitPullRequestClosed, type LucideIcon } from 'lucide-react';
import { isPullRequestLive } from '@/lib/pullRequests';
import type { PullRequestLink } from '@/types/redesign';

const PULL_REQUEST_LOOK: Record<PullRequestLink['state'], { icon: LucideIcon; tone: string; word: string }> = {
    open: { icon: GitPullRequest, tone: 'bg-ok-soft text-ok', word: 'open' },
    draft: { icon: GitPullRequest, tone: 'bg-panel-2 text-muted', word: 'draft' },
    merged: { icon: GitMerge, tone: 'bg-merged-soft text-merged', word: 'merged' },
    closed: { icon: GitPullRequestClosed, tone: 'bg-panel-2 text-muted', word: 'closed' },
};

/** The number of a pull request as a link to GitHub, in the colour of its state; its checks win while they run or fail. */
export function PullRequestNumber({ pullRequest }: { pullRequest: PullRequestLink }) {
    const { icon: Icon, tone, word } = PULL_REQUEST_LOOK[pullRequest.state];
    const checks = isPullRequestLive(pullRequest) ? pullRequest.ciStatus : 'none';

    return (
        <a
            href={pullRequest.url}
            target="_blank"
            rel="noreferrer"
            aria-label={`Pull request ${pullRequest.number} in ${pullRequest.repo}, ${word}${checks === 'failing' ? ', checks failed' : checks === 'pending' ? ', checks are running' : ''}, opens in GitHub`}
            className={cn('relative z-10 inline-flex h-6 shrink-0 items-center gap-1 rounded-chip px-1.5 font-mono text-[12px] font-medium hover:underline max-sm:h-8', checks === 'failing' ? 'bg-fail-soft text-fail' : checks === 'pending' ? 'bg-info-soft text-info' : tone)}
            data-testid="board-pull-request"
        >
            <Icon size={12} aria-hidden />#{pullRequest.number}
        </a>
    );
}
