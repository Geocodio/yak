import { Button, Skeleton, cn } from '@geocodio/console-ui';
import { ArrowLeft, GitCommitHorizontal, TriangleAlert } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Fold } from '@/components/Fold';
import { RichTooltip, TipTitle } from '@/components/RichTooltip';
import { clockTime } from '@/components/threads/reviews/reviewWords';
import { formatAgo, formatCount } from '@/lib/format';
import { useContentEntrance } from '@/lib/useContentEntrance';
import { SEVERITY_DOT, severityLabel } from '@/components/threads/reviews/reviewWords';
import type { ThreadData } from '@/types/threads';
import type { ThreadDiffFile } from '@/types/thread-changes';
import type { ReviewFindingDetail, ReviewRange } from '@/types/reviews';
import type { InlineMarker } from '../changes/DiffViewer';
import { FileCard } from '../changes/FileCard';
import { OPEN_BY_DEFAULT } from '../changes/useThreadDiff';
import { FindingMarker } from './FindingParts';
import { rangeFileOf, summarizeTouches, TOUCH_LABEL } from './rangeTouches';
import { useReviewCodeActions, type ReviewPullRequestRef } from './reviewFocus';
import { useReviewFindings, useReviewRange } from './useReviewCode';

/** How many commits the list shows before "N more commits". */
const SHOWN_COMMITS = 5;

const STATUS: Record<string, ThreadDiffFile['status']> = { added: 'added', removed: 'deleted', renamed: 'renamed' };

/** A file of GitHub's comparison as the diff cards know a changed file. A patch GitHub left out of a changed file means it was too large. */
function asDiffFile(file: ReviewRange['files'][number], index: number, repo: string): ThreadDiffFile {
    return { id: index, repo, path: file.path, oldPath: file.oldPath, status: STATUS[file.status] ?? 'modified', additions: file.additions, deletions: file.deletions, isBinary: false, sizeBytes: null, isTooLarge: file.patch === null && file.additions + file.deletions > 0 };
}

function plural(count: number, word: string): string {
    return `${formatCount(count)} ${word}${count === 1 ? '' : 's'}`;
}

/** One line of the list of commits. */
function commitRow(commit: ReviewRange['commits'][number]) {
    return (
        <li key={commit.sha} className="flex items-baseline gap-2 px-3 py-1.5 text-[12.5px]" data-testid="range-commit">
            <GitCommitHorizontal size={13} aria-hidden className="shrink-0 self-center text-muted" />
            <code className="shrink-0 font-mono text-[12px] text-muted">{commit.sha.slice(0, 7)}</code>
            <span className="min-w-0 flex-1 truncate text-body" title={commit.message}>{commit.message}</span>
            <span className="shrink-0 text-muted">
                {commit.author}
                {commit.at !== null && ` · ${formatAgo(commit.at)}`}
            </span>
        </li>
    );
}

function Commits({ commits }: { commits: ReviewRange['commits'] }) {
    const [isOpen, setIsOpen] = useState(false);

    return (
        <section className="rounded-card border border-hair bg-panel" aria-label="Commits since the review" data-testid="range-commits">
            <ul className="m-0 flex list-none flex-col divide-y divide-hair p-0">
                {commits.slice(0, SHOWN_COMMITS).map(commitRow)}
            </ul>
            <Fold isOpen={isOpen}>
                <ul className="m-0 flex list-none flex-col divide-y divide-hair border-t border-hair p-0">{commits.slice(SHOWN_COMMITS).map(commitRow)}</ul>
            </Fold>
            {commits.length > SHOWN_COMMITS && (
                <button type="button" onClick={() => setIsOpen((open) => !open)} aria-expanded={isOpen} className="w-full cursor-pointer border-t border-hair px-3 py-1.5 text-left text-[12.5px] text-muted hover:bg-panel-2" data-testid="range-commits-more">
                    {isOpen ? 'Fewer commits' : `${commits.length - SHOWN_COMMITS} more ${commits.length - SHOWN_COMMITS === 1 ? 'commit' : 'commits'}`}
                </button>
            )}
        </section>
    );
}

/** Which open findings the commits touched, by file and by lines. No model is asked: the re-review confirms what was fixed. */
function TouchesBox({ findings, range, onOpen }: { findings: ReviewFindingDetail[]; range: ReviewRange; onOpen: (id: number) => void }) {
    const { touching, untouchedCount } = summarizeTouches(findings, range.files);

    return (
        <section className="rounded-card border border-hair bg-panel" aria-label="Open findings these commits touch" data-testid="range-touches">
            <h3 className="m-0 border-b border-hair px-3 py-2 text-[13px] font-medium text-body" data-testid="range-touches-title">
                Touches {touching.length} of {findings.length} open {findings.length === 1 ? 'finding' : 'findings'}
            </h3>
            {touching.length > 0 && (
                <ul className="m-0 flex list-none flex-col divide-y divide-hair p-0">
                    {touching.map(({ finding, touch }) => (
                        <li key={finding.id}>
                            <button type="button" onClick={() => onOpen(finding.id)} className="flex w-full cursor-pointer items-center gap-2 px-3 py-1.5 text-left text-[12.5px] hover:bg-panel-2" data-testid={`range-touch-${finding.id}`} data-touch={touch}>
                                <span aria-hidden className={cn('size-1.5 shrink-0 rounded-pill', finding.isQuestion ? 'border border-faint bg-transparent' : SEVERITY_DOT[finding.severity])} />
                                <span className="sr-only">{severityLabel(finding)}: </span>
                                <code className="min-w-0 flex-1 truncate font-mono text-[12px] text-body">
                                    {finding.file}:{finding.line}
                                </code>
                                <span className="shrink-0 text-muted">{TOUCH_LABEL[touch]}</span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {untouchedCount > 0 && (
                <p className="m-0 border-t border-hair px-3 py-2 text-[12.5px] text-muted first:border-t-0" data-testid="range-untouched">
                    {untouchedCount} other open {untouchedCount === 1 ? 'finding is' : 'findings are'} in files these commits don't touch.
                </p>
            )}
            <p className="m-0 border-t border-hair px-3 py-2 text-[11.5px] text-muted">A guess from the changed lines. The next review confirms which findings are fixed.</p>
        </section>
    );
}

type Props = {
    thread: ThreadData;
    pullRequest: ReviewPullRequestRef;
    isNarrow: boolean;
    onBack: () => void;
};

/**
 * The commits pushed to a pull request since Yak's review, in the Files panel: what changed, which open findings the
 * changes touch, and the diff of the range with the open findings marked on the lines they were raised on.
 */
export function ReviewRangeView({ thread, pullRequest, isNarrow, onBack }: Props) {
    const { range: fetched, error, retry } = useReviewRange(thread.id, pullRequest);
    const { findings: allFindings } = useReviewFindings(thread.id, pullRequest);
    const findings = useMemo(() => allFindings?.filter((finding) => finding.isOpen) ?? null, [allFindings]);
    const actions = useReviewCodeActions();
    const [expanded, setExpanded] = useState<Record<string, boolean>>({});
    const [viewed, setViewed] = useState<Set<string>>(new Set());
    const range = fetched?.data ?? null;
    const entrance = useContentEntrance((fetched === null && error === null) || fetched?.state === 'loading');
    const files = useMemo(() => (range?.files ?? []).map((file, index) => asDiffFile(file, index, pullRequest.repo)), [range, pullRequest.repo]);
    const open = (id: number) => actions?.openFinding(pullRequest, id);

    const markersOf = (file: ThreadDiffFile): InlineMarker[] =>
        range === null
            ? []
            : (findings ?? [])
                  .filter((finding) => rangeFileOf(finding.file, range.files)?.path === file.path)
                  .map((finding) => ({ id: `finding-${finding.id}`, side: 'old', line: finding.line, node: <FindingMarker finding={finding} onOpen={() => open(finding.id)} /> }));

    const additions = range?.files.reduce((total, file) => total + file.additions, 0) ?? 0;
    const deletions = range?.files.reduce((total, file) => total + file.deletions, 0) ?? 0;

    return (
        <div className="flex min-h-0 flex-1 flex-col" data-testid="review-range-view">
            <header className="flex min-h-[45px] shrink-0 flex-wrap items-center gap-x-3 gap-y-1 border-b border-hair px-3 py-2">
                <Button variant="secondary" className="h-7" icon={<ArrowLeft size={12} />} onClick={onBack} data-testid="range-back">
                    Back to changes
                </Button>
                <h2 className="m-0 text-[13px] font-medium text-body" data-testid="range-title">
                    Changes since Yak's review
                    {range !== null && (
                        <span className="font-normal text-muted">
                            {' '}
                            · <code className="font-mono text-[12px]">{range.from.slice(0, 7)}</code> → <code className="font-mono text-[12px]">{range.to.slice(0, 7)}</code> ·{' '}
                            <span className="font-mono text-[12px] font-medium tabular-nums">
                                <span className="text-ok">+{formatCount(additions)}</span> <span className="text-fail">−{formatCount(deletions)}</span>
                            </span>
                        </span>
                    )}
                </h2>
                <span className="text-[12.5px] text-muted">#{pullRequest.number}</span>
            </header>
            <div className="min-h-0 flex-1 overflow-auto bg-app" data-testid="range-pane">
                <div className={cn('flex flex-col gap-3.5 p-3.5 max-lg:p-2.5', entrance)}>
                    {fetched === null && error === null && <Skeleton className="h-16 w-full rounded-card" />}
                    {fetched === null && error !== null && (
                        <p className="text-[13px] text-muted" data-testid="range-error">Could not load the changes ({error}).</p>
                    )}
                    {fetched?.state === 'loading' && (
                        <div className="flex flex-col gap-2" data-testid="range-loading" aria-busy="true" aria-label="Loading the commits">
                            <Skeleton className="h-16 w-full rounded-card" />
                            <Skeleton className="h-24 w-full rounded-card" />
                        </div>
                    )}
                    {fetched?.state === 'unreachable' && range === null && (
                        <div className="flex max-w-[380px] flex-col items-start gap-1.5" data-testid="range-unreachable">
                            <span className="inline-flex items-center gap-1.5 text-[13px] font-medium text-body">
                                <TriangleAlert size={14} aria-hidden className="text-warn" />
                                Could not load the commits from GitHub
                            </span>
                            <Button variant="secondary" className="h-7" onClick={retry}>
                                Retry
                            </Button>
                        </div>
                    )}
                    {fetched !== null && fetched.state !== 'loading' && fetched.state !== 'unreachable' && range === null && (
                        <p className="text-[13px] text-muted" data-testid="range-none">No commits were pushed since Yak's review.</p>
                    )}
                    {range !== null && fetched?.state === 'unreachable' && (
                        <p className="m-0 flex items-center gap-1.5 text-[11.5px] text-muted" data-testid="range-stale">
                            <RichTooltip content={<><TipTitle>GitHub didn't answer</TipTitle>{fetched.updatedAt === null ? 'These are the last commits Yak read.' : `These commits are from ${clockTime(fetched.updatedAt)}. Everything else is current.`}</>}>
                                <span tabIndex={0} className="cursor-help underline decoration-dotted underline-offset-[3px]">
                                    {fetched.updatedAt === null ? 'Not updated' : `Updated ${formatAgo(fetched.updatedAt)}`}
                                </span>
                            </RichTooltip>
                            <span aria-hidden>·</span>
                            <button type="button" onClick={retry} className="cursor-pointer text-accent-text hover:underline" data-testid="range-retry">
                                Retry
                            </button>
                        </p>
                    )}
                    {range !== null && (
                        <>
                            <p className="m-0 text-[12.5px] text-muted" data-testid="range-summary">
                                {plural(range.commits.length, 'commit')} · {plural(range.files.length, 'file')} changed
                                {range.isTruncated && ' · GitHub lists only the first 100 files'}
                            </p>
                            <Commits commits={range.commits} />
                            {findings !== null && <TouchesBox findings={findings} range={range} onOpen={open} />}
                            {files.map((file, index) => {
                                const key = file.path;
                                const isCollapsed = expanded[key] === undefined ? index >= OPEN_BY_DEFAULT : !expanded[key];

                                return (
                                    <FileCard
                                        key={key}
                                        file={file}
                                        fileKey={key}
                                        label={file.path}
                                        threadId={thread.id}
                                        mode="unified"
                                        isCollapsed={isCollapsed}
                                        isActive={false}
                                        isViewed={viewed.has(key)}
                                        canExpand={false}
                                        isNarrow={isNarrow}
                                        patch={range.files[index].patch}
                                        inline={markersOf(file)}
                                        onToggleCollapsed={() => setExpanded((current) => ({ ...current, [key]: isCollapsed }))}
                                        onToggleViewed={() => setViewed((current) => { const next = new Set(current); if (!next.delete(key)) { next.add(key); } return next; })}
                                    />
                                );
                            })}
                        </>
                    )}
                </div>
            </div>
        </div>
    );
}
