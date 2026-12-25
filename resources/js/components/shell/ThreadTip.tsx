import { cn } from '@geocodio/console-ui';
import { Eye, Globe, Lock, Users } from 'lucide-react';
import type { ReactElement, ReactNode } from 'react';
import { RichTooltip, TipTitle } from '@/components/RichTooltip';
import { stateDetail, subThreadSummary } from '@/components/shell/threadRowState';
import { ThreadStateIcon } from '@/components/shell/ThreadStateIcon';
import { NEEDS_OWNER_LABEL, STATE_LABELS, STATE_LINE_TONE, stateOf } from '@/components/shell/threadStates';
import { stateWord, toneOf } from '@/components/threads/board/boardWords';
import { pullRequestLook } from '@/components/threads/board/PullRequestNumber';
import { StateIcon, TONE_TEXT } from '@/components/threads/board/StateIcon';
import { ReviewGlyphChip } from '@/components/threads/reviews/ReviewGlyphChip';
import { glyphLabel } from '@/components/threads/reviews/reviewWords';
import { SMALL_MARK, WORK_TYPES, sourceIcon, type MarkIcon } from '@/components/threads/threadMarks';
import { clockTime, formatDayLabel } from '@/lib/format';
import { pullRequestStatusText } from '@/lib/pullRequests';
import { WORKSPACE_SLUG } from '@/threads/workspaceRepository';
import type { ThreadListRow } from '@/types/shell';

/** How many pull requests the tooltip lists before it counts the rest. */
const PULL_REQUESTS_SHOWN = 6;

function Line({ label, children }: { label: string; children: ReactNode }) {
    return (
        <>
            <dt>{label}</dt>
            <dd className="min-w-0 text-body [overflow-wrap:anywhere]">{children}</dd>
        </>
    );
}

/** An icon of the row beside its name, so the tooltip teaches the icons without a legend. */
function Marked({ icon: Icon, children }: { icon: MarkIcon; children: ReactNode }) {
    return (
        <span className="flex gap-1.5">
            <span className="flex h-[18px] shrink-0 items-center text-muted">
                <Icon {...SMALL_MARK} />
            </span>
            <span className="min-w-0">{children}</span>
        </span>
    );
}

/** A sub-thread has its state on the plan board; a main thread has its state for the viewer. */
function StateLine({ row, isClaimable }: { row: ThreadListRow; isClaimable: boolean }) {
    const state = stateOf(row);
    const { icon, tone, label, detail } =
        row.reviewKind != null
            ? { icon: <Eye size={14} />, tone: 'text-accent-text', label: 'Needs review', detail: null }
            : row.state !== undefined
              ? { icon: <StateIcon state={row.state} size={14} />, tone: TONE_TEXT[toneOf(row.state)], label: row.stateText || stateWord({ state: row.state, stateText: '' }), detail: null }
              : {
                    icon: <ThreadStateIcon state={state} isFailed={row.isFailed} isQueued={row.isQueued === true} />,
                    tone: state === 'needs_you' && row.isFailed ? 'text-fail' : STATE_LINE_TONE[state],
                    label: isClaimable ? NEEDS_OWNER_LABEL : STATE_LABELS[state],
                    detail: stateDetail(row),
                };

    return (
        <span className={cn('mt-1 flex gap-1.5', tone)} data-testid="thread-tip-state">
            <span className="flex h-[18px] shrink-0 items-center" aria-hidden>
                {icon}
            </span>
            <span className="min-w-0 [overflow-wrap:anywhere]">
                <span className="font-semibold">{label}</span>
                {detail === null ? null : ` · ${detail}`}
            </span>
        </span>
    );
}

function PullRequestLine({ pullRequest, repo }: { pullRequest: ThreadListRow['pullRequests'][number]; repo: string }) {
    const { icon: Icon, tone } = pullRequestLook(pullRequest);

    return (
        <span className="block">
            <span className={cn('tnum mr-1.5 inline-flex h-[18px] items-center gap-1 rounded-chip px-1.5 font-mono text-[11px] font-medium', tone)}>
                <Icon size={10} aria-hidden />#{pullRequest.number}
            </span>
            {pullRequestStatusText(pullRequest)}
            {pullRequest.repo === repo ? null : <span className="block font-mono text-[11px] text-muted">{pullRequest.repo}</span>}
            {pullRequest.review ? (
                <span className="flex gap-1.5 text-muted">
                    <span className="flex h-[18px] shrink-0 items-center" aria-hidden>
                        <ReviewGlyphChip glyph={pullRequest.review} />
                    </span>
                    <span className="block first-letter:uppercase">{glyphLabel(pullRequest.review)}</span>
                </span>
            ) : null}
        </span>
    );
}

function ThreadTipContent({ row, here, isClaimable }: { row: ThreadListRow; here: string; isClaimable: boolean }) {
    const { source, starter, pullRequests } = row;
    const hiddenPullRequests = pullRequests.length - PULL_REQUESTS_SHOWN;
    const subThreads = subThreadSummary(row.children);

    return (
        <>
            <span className="[overflow-wrap:anywhere]"><TipTitle>{row.title}</TipTitle></span>
            <StateLine row={row} isClaimable={isClaimable} />
            {row.needsYouDetail ? <span className={cn('mt-1.5 block rounded-control px-2 py-1 text-body [overflow-wrap:anywhere]', row.isFailed ? 'bg-fail-soft' : 'bg-panel-2')}>{row.needsYouDetail}</span> : null}
            <dl className="mt-2 grid grid-cols-[auto_1fr] gap-x-3 gap-y-[3px] border-t border-hair pt-2">
                {row.workType ? <Line label="Type"><Marked icon={WORK_TYPES[row.workType].icon}>{WORK_TYPES[row.workType].label}</Marked></Line> : null}
                <Line label="Started from"><Marked icon={sourceIcon(source.key)}>{source.reference ? `${source.label} ${source.reference}` : source.label}, by {starter.name}</Marked></Line>
                {row.repo === '' ? null : (
                    <Line label="Repository">
                        {row.repo === WORKSPACE_SLUG ? 'No repository' : <span className="font-mono">{row.repo}</span>}
                        {row.isPublic ? <Marked icon={Globe}>Public, anyone can read it</Marked> : null}
                    </Line>
                )}
                {pullRequests.length === 0 ? null : (
                    <Line label={pullRequests.length === 1 ? 'Pull request' : 'Pull requests'}>
                        <span className="flex flex-col gap-[3px]">
                            {pullRequests.slice(0, PULL_REQUESTS_SHOWN).map((pullRequest) => <PullRequestLine key={pullRequest.url} pullRequest={pullRequest} repo={row.repo} />)}
                            {hiddenPullRequests > 0 ? <span className="text-muted">and {hiddenPullRequests} more</span> : null}
                        </span>
                    </Line>
                )}
                {subThreads === null ? null : <Line label="Sub-threads">{subThreads}</Line>}
                {row.failureCount > 1 ? <Line label="Failures">{row.failureCount} threads with this title</Line> : null}
                <Line label="Visibility"><Marked icon={row.isPrivate && !row.isShared ? Lock : Users}>{row.isPrivate ? (row.isShared ? 'Shared with some people' : 'Private') : 'Shared with the team'}</Marked></Line>
                {here === '' ? null : <Line label="Here now">{here}</Line>}
                {row.lastActivityAt === null ? null : <Line label="Last activity">{formatDayLabel(row.lastActivityAt)}, {clockTime(row.lastActivityAt)}</Line>}
            </dl>
        </>
    );
}

/** Everything a row of the thread list knows, in full, beside the list: the narrow row cuts off the title and hides the repository behind the state. */
export function ThreadTip({ row, here = '', isClaimable = false, children }: { row: ThreadListRow; /** The other people who have the thread open. */ here?: string; isClaimable?: boolean; children: ReactElement }) {
    return (
        <RichTooltip side="right" align="start" className="w-[320px] max-w-[calc(100vw-16px)]" content={<ThreadTipContent row={row} here={here} isClaimable={isClaimable} />}>
            {children}
        </RichTooltip>
    );
}
