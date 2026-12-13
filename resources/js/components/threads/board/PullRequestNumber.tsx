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

/** The icon, the colours and the words of a pull request, the same wherever its number stands; its checks win while they run, fail or never answer. */
export function pullRequestLook(pullRequest: PullRequestLink): { icon: LucideIcon; tone: string; words: string } {
    const { icon, tone, word } = PULL_REQUEST_LOOK[pullRequest.state];
    const checks = isPullRequestLive(pullRequest) ? pullRequest.ciStatus : 'none';

    if (checks === 'failing') {
        return { icon, tone: 'bg-fail-soft text-fail', words: `${word}, checks failed` };
    }
    if (checks === 'no_answer') {
        return { icon, tone: 'bg-fail-soft text-fail', words: `${word}, no answer from CI` };
    }

    return checks === 'pending' ? { icon, tone: 'bg-info-soft text-info', words: `${word}, checks are running` } : { icon, tone, words: word };
}

/** The number of a pull request as a link to GitHub. */
export function PullRequestNumber({ pullRequest }: { pullRequest: PullRequestLink }) {
    const { icon: Icon, tone, words } = pullRequestLook(pullRequest);

    return (
        <a
            href={pullRequest.url}
            target="_blank"
            rel="noreferrer"
            aria-label={`Pull request ${pullRequest.number} in ${pullRequest.repo}, ${words}, opens in GitHub`}
            className={cn('relative z-10 inline-flex h-6 shrink-0 items-center gap-1 rounded-chip px-1.5 font-mono text-[12px] font-medium hover:underline max-sm:h-8', tone)}
            data-testid="board-pull-request"
        >
            <Icon size={12} aria-hidden />#{pullRequest.number}
        </a>
    );
}
