import { formatTime } from '@/components/shell/formatTime';
import { ThreadStateIcon } from '@/components/shell/ThreadStateIcon';
import { openNewThread } from '@/components/Sidebar';
import type { UnthreadedPullRequest } from '@/types/shell';

/** One of the person's open pull requests that no thread works on. The title opens it on GitHub; Continue starts a thread on it. */
export function UnthreadedPullRequestRow({ pullRequest, repoName }: { pullRequest: UnthreadedPullRequest; repoName: (slug: string) => string }) {
    const { repo, number, title, url, isDraft, updatedAt } = pullRequest;

    return (
        <div className="group/row relative flex min-w-0 flex-col gap-0.5 rounded-control px-2 py-1.5 text-muted hover:bg-panel-2 focus-within:bg-panel-2 max-md:py-2.5" data-testid={`pull-request-row-${repo}#${number}`} data-list-part={`pull:${url}`}>
            <span className="flex items-center gap-2">
                <ThreadStateIcon state="pull_request" />
                <a href={url} target="_blank" rel="noreferrer" className="min-w-0 flex-1 truncate text-[13px] text-body after:absolute after:inset-0 focus-visible:outline-none" title={title}>
                    {title}
                </a>
                <span className="tnum shrink-0 text-[11px] text-faint">{formatTime(updatedAt)}</span>
            </span>
            <span className="flex min-h-5 items-center gap-2 pl-[22px] text-[11.5px]">
                <span className="min-w-0 flex-1 truncate font-mono">
                    {repoName(repo)} #{number}
                    {isDraft ? ' · draft' : ''}
                </span>
                <button
                    type="button"
                    onClick={() => openNewThread({ pullRequest: { repo, number } })}
                    aria-label={`Continue #${number} in a new thread`}
                    data-testid={`pull-request-continue-${number}`}
                    className="relative inline-flex h-5 shrink-0 items-center rounded-control bg-body px-2 text-[11px] font-medium text-app opacity-0 transition-opacity duration-150 group-hover/row:opacity-100 group-focus-within/row:opacity-100 max-md:opacity-100 motion-reduce:transition-none"
                >
                    Continue
                </button>
            </span>
        </div>
    );
}
