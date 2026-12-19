import { Badge, Tooltip } from '@geocodio/console-ui';
import { GitPullRequest } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { show } from '@/routes/threads/pull-requests';
import { checksBadge } from '@/threads/panels/pull-requests/pullRequestsState';
import { useJson } from '@/threads/panels/useJson';
import type { PullRequestRow, ThreadPullRequestsData } from '@/types/thread-pull-requests';

/** The thread's pull requests as chips under the conversation, fed by the Pull requests panel endpoint. */
export function PullRequestChips({ threadId, lastActivityAt }: { threadId: string; lastActivityAt: string | null }) {
    const { data } = useJson<ThreadPullRequestsData>(`${show.url(threadId)}?at=${encodeURIComponent(lastActivityAt ?? '')}`);

    if (data === null || data.pullRequests.length === 0) {
        return null;
    }

    return (
        <div className="ml-9 flex flex-col gap-2" data-testid="conversation-pull-requests">
            {data.pullRequests.map((row) => (
                <PullRequestChip key={row.rowId} row={row} />
            ))}
        </div>
    );
}

/** One pull request on a single line; when its reference or title is cut off, hovering shows the full text. */
function PullRequestChip({ row }: { row: PullRequestRow }) {
    const [chip, setChip] = useState<HTMLAnchorElement | null>(null);
    const isTruncated = useHasTruncatedText(chip);
    const badge = checksBadge(row);
    const reference = `${row.repo}${row.number !== null ? `#${row.number}` : ''}`;
    const titleText = useMemo(() => new DOMParser().parseFromString(row.titleHtml, 'text/html').body.textContent ?? row.title, [row.titleHtml, row.title]);

    const link = (
        <a ref={setChip} href={row.url} target="_blank" rel="noreferrer" data-testid={`conversation-pr-chip-${row.repo}`} className="flex min-w-0 items-center gap-2.5 rounded-card border border-hair bg-panel px-3 py-2 text-[13px] text-body transition-colors hover:bg-panel-2">
            <GitPullRequest size={13} aria-hidden className="shrink-0 text-muted" />
            <span data-truncates className="min-w-0 truncate font-mono">{reference}</span>
            <span data-truncates className="min-w-0 flex-1 truncate text-muted [&_code]:font-mono [&_code]:text-[12px]" dangerouslySetInnerHTML={{ __html: row.titleHtml }} />
            {badge !== null && <Badge tone={badge.tone} className="shrink-0 whitespace-nowrap">{badge.label}</Badge>}
        </a>
    );

    return isTruncated ? <Tooltip label={`${reference} ${titleText}`}>{link}</Tooltip> : link;
}

/** Whether any `[data-truncates]` child of the element is cut off by its ellipsis, rechecked when the element resizes. */
function useHasTruncatedText(element: HTMLElement | null): boolean {
    const [isTruncated, setIsTruncated] = useState(false);

    useEffect(() => {
        if (element === null) {
            return;
        }

        const measure = () => setIsTruncated(Array.from(element.querySelectorAll<HTMLElement>('[data-truncates]')).some((child) => child.scrollWidth > child.clientWidth));
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(element);

        return () => observer.disconnect();
    }, [element]);

    return isTruncated;
}
