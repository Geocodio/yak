import { cn } from '@geocodio/console-ui';
import { GitMerge, GitPullRequest, GitPullRequestClosed, GitPullRequestDraft, type LucideIcon } from 'lucide-react';
import type { CSSProperties } from 'react';
import { PRIORITIES } from '@/lib/linearTickets';
import type { LinearLabel, LinearPullRequest, RelatedTicket } from '@/types/linear';

/** The ring of a state in the colour it has in Linear, fuller as the work gets on. `.linear-state` also draws it in rendered text. */
export function StateIcon({ state: { stateName, stateType, stateColor, stateProgress }, isNamed = true }: { state: Pick<RelatedTicket, 'stateName' | 'stateType' | 'stateColor' | 'stateProgress'>; /** False where the name of the state stands beside it. */ isNamed?: boolean }) {
    return <span {...(isNamed ? { role: 'img', 'aria-label': stateName, title: stateName } : { 'aria-hidden': true })} className="linear-state" data-type={stateType} style={{ '--state-color': stateColor, '--state-progress': stateProgress } as CSSProperties} />;
}

export function PriorityIcon({ priority, isNamed = true }: { priority: number; isNamed?: boolean }) {
    const label = PRIORITIES[priority] === undefined ? 'No priority' : `${PRIORITIES[priority]} priority`;

    return (
        <svg width="16" height="16" viewBox="0 0 16 16" {...(isNamed ? { role: 'img', 'aria-label': label } : { 'aria-hidden': true })} className={cn('shrink-0', priority === 1 ? 'text-fail' : 'text-muted')}>
            {priority === 1 ? (
                <>
                    <rect x="1" y="1" width="14" height="14" rx="3.5" fill="currentColor" />
                    <path d="M8 4.2v4.6M8 11.4v.2" stroke="var(--panel)" strokeWidth="1.9" strokeLinecap="round" />
                </>
            ) : PRIORITIES[priority] === undefined ? (
                <path d="M2.5 8h2.2M7 8h2.2M11.4 8h2.2" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" opacity="0.6" />
            ) : (
                // High has three bars, low has one.
                [1, 2, 3].map((bar) => <rect key={bar} x={1.5 + (bar - 1) * 4.6} y={11 - bar * 2.8} width="3" height={bar * 2.8 + 3} rx="1" fill="currentColor" opacity={bar > 5 - priority ? 0.3 : 1} />)
            )}
        </svg>
    );
}

export function PointsIcon() {
    return (
        <svg width="13" height="13" viewBox="0 0 14 14" aria-hidden="true" className="shrink-0">
            <path d="M7 2.5 12 11.5H2Z" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinejoin="round" />
        </svg>
    );
}

export const pointsLabel = (estimate: number): string => `${estimate} ${estimate === 1 ? 'point' : 'points'}`;

export function LabelPill({ label, className }: { label: LinearLabel; className?: string }) {
    return (
        <span className={cn('inline-flex h-5 max-w-full items-center gap-1.5 rounded-full border border-hair bg-panel px-[7px] text-[11.5px] text-muted', className)}>
            <span className="size-2 shrink-0 rounded-full" style={{ background: label.color }} aria-hidden="true" />
            <span className="truncate">{label.name}</span>
        </span>
    );
}

const PULL_REQUESTS: Record<string, { icon: LucideIcon; tone: string; word: string }> = {
    open: { icon: GitPullRequest, tone: 'text-ok', word: 'open' },
    draft: { icon: GitPullRequestDraft, tone: 'text-muted', word: 'draft' },
    merged: { icon: GitMerge, tone: 'text-merged', word: 'merged' },
    closed: { icon: GitPullRequestClosed, tone: 'text-fail', word: 'closed' },
};
const UNKNOWN_PULL_REQUEST = { icon: GitPullRequest, tone: 'text-muted', word: null };

export const pullRequestLook = ({ state }: LinearPullRequest): { icon: LucideIcon; tone: string; word: string | null } => (state === null ? UNKNOWN_PULL_REQUEST : PULL_REQUESTS[state]);

/** The pull requests of a ticket in one chip. With more than one it takes the look of the one that is furthest from done. */
export function PullRequestChip({ pullRequests }: { pullRequests: LinearPullRequest[] }) {
    if (pullRequests.length === 0) {
        return null;
    }
    const lead = pullRequests.find(({ state }) => state === 'open') ?? pullRequests.find(({ state }) => state === 'draft') ?? pullRequests[0];
    const { icon: Icon, tone, word } = pullRequestLook(lead);

    return (
        <span className="inline-flex h-[21px] shrink-0 items-center gap-1 rounded-[5px] border border-hair bg-panel px-1.5 text-[11.5px] tabular-nums text-muted" title={pullRequests.map((pull) => `#${pull.number} ${pull.title}`).join('\n')}>
            <Icon size={13} className={tone} aria-hidden="true" />
            {pullRequests.length === 1 ? `#${lead.number}` : `${pullRequests.length} PRs`}
            {word !== null && <span className="sr-only"> {word}</span>}
        </span>
    );
}
