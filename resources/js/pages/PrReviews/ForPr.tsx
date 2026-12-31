import { Head, Link, useForm, usePoll } from '@inertiajs/react';
import { Badge, Button, PageHeader, StatusPill, cn, type StatusPillTone } from '@geocodio/console-ui';
import { ChevronRight, ExternalLink } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { useCommandPaletteActions } from '@/commandPalette/useCommandPaletteActions';
import type { PaletteAction } from '@/commandPalette/types';
import { useEmbed } from '@/embed/useEmbed';
import { AppLayout } from '@/layouts/AppLayout';
import { SETTINGS_COLUMN, settingsCrumbs } from '@/layouts/SettingsLayout';
import { Prose } from '@/components/Prose';
import { FindingsBlock } from '@/components/shared/FindingsBlock';
import { ReviewPipeline } from '@/components/prReviews/ReviewPipeline';
import { SourceLink } from '@/components/threads/header/SourceLink';
import { formatWhen } from '@/lib/format';
import { RunLogOverlay, runLogMeta, type RunLogTarget } from '@/components/threads/conversation/RunLogOverlay';
import { rerun } from '@/routes/pr-reviews/for-pr';
import { rerun as rerunRun } from '@/routes/pr-reviews/for-pr/runs';
import { show as showThread } from '@/routes/threads';
import type { PageProps } from '@/types/shared';
import { isWaitingOn } from '@/components/async/asyncState';
import { JobFailure } from '@/components/async/JobFailure';
import { PendingAction } from '@/components/async/PendingAction';
import { useLiveProps } from '@/components/async/useLiveProps';
import type { ActionRun } from '@/types/async';
import type { PullRequestThreadHold } from '@/types/reviews';
import { Fold } from '@/components/Fold';
import type { PrReviewForPrSummary, PrReviewPullRequest, PrReviewRun, PrReviewRunStatus } from '@/types/prReviews';

type Props = PageProps<{
    pr: PrReviewForPrSummary;
    runs: PrReviewRun[];
    pullRequest: PrReviewPullRequest;
    description: string | null;
    modelLabels: Record<string, string>;
    /** The latest re-run of the review, while pending or just finished. */
    actionRun: ActionRun | null;
    /** Whether a thread holds the pull request. */
    threadHold?: PullRequestThreadHold | null;
}>;

const STATUS: Record<PrReviewRunStatus, { label: string; tone: 'ok' | 'fail' | 'info' | 'neutral' }> = {
    queued: { label: 'Queued', tone: 'neutral' },
    reviewing: { label: 'Checking', tone: 'info' },
    reviewed: { label: 'Checked', tone: 'ok' },
    failed: { label: 'Failed', tone: 'fail' },
    cancelled: { label: 'Cancelled', tone: 'neutral' },
};

const linkButtonClass = 'inline-flex h-8 items-center gap-1.5 rounded-[8px] border border-hair bg-panel px-3 text-[13px] font-medium text-body hover:bg-panel-2';
const formatDuration = (seconds: number) => (seconds < 60 ? `${seconds}s` : `${Math.round(seconds / 60)}m`);
const formatCost = (usd: number) => `$${usd.toFixed(2)}`;

function RunMeta({ run, modelLabels }: { run: PrReviewRun; modelLabels: Record<string, string> }) {
    const parts = [
        formatWhen(run.startedAt),
        run.commit !== null ? <span key="c">commit <span className="font-mono">{run.commit}</span></span> : null,
        run.model === null ? null : (modelLabels[run.model] ?? run.model),
        run.stepCount > 0 ? `${run.stepCount} ${run.stepCount === 1 ? 'step' : 'steps'}` : null,
        run.durationSeconds > 0 ? formatDuration(run.durationSeconds) : null,
        run.costUsd > 0 ? formatCost(run.costUsd) : null,
    ].filter((part) => part !== null);

    return (
        <span className="min-w-0 text-[12px] text-muted">
            {parts.map((part, index) => (
                <span key={index}>
                    {index > 0 && ' · '}
                    {part}
                </span>
            ))}
        </span>
    );
}

function RunCard({ run, pr, modelLabels, isNewest, isShown, onToggle, onOpenLog }: { run: PrReviewRun; pr: PrReviewForPrSummary; modelLabels: Record<string, string>; isNewest: boolean; isShown: boolean; onToggle: () => void; onOpenLog: () => void }) {
    const form = useForm({});
    const isEmbed = useEmbed() !== null;
    const [showDetails, setShowDetails] = useState(false);
    const status = STATUS[run.status];
    const title = run.scope === 'incremental' ? 'Incremental check' : 'Full check';
    const findingCount = run.counts.mustFix + run.counts.shouldFix + run.counts.consider;
    const isFailed = run.status === 'failed';
    const isExpanded = isNewest || isFailed || isShown;
    const canToggle = !isNewest && !isFailed;

    return (
        <div id={`run-${run.id}`} className={cn('scroll-mt-4 rounded-card border border-hair p-4 shadow-card', isFailed ? 'bg-fail-soft' : 'bg-panel')} data-testid={`review-run-${run.id}`} data-status={run.status} data-expanded={isExpanded}>
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                <Badge tone={status.tone}>{status.label}</Badge>
                <b className="text-[13px] text-body">{title}</b>
                <RunMeta run={run} modelLabels={modelLabels} />
                <span className="flex-1" />
                {!isExpanded && findingCount > 0 && (
                    <span className="text-[12px] text-muted">
                        {findingCount} {findingCount === 1 ? 'finding' : 'findings'}, {run.resolvedCount} resolved
                    </span>
                )}
                {isExpanded && (
                    <Button variant="secondary" onClick={onOpenLog} data-testid="run-full-log">
                        Full log
                    </Button>
                )}
                {canToggle && (
                    <Button variant="secondary" onClick={onToggle} data-testid={isExpanded ? 'run-hide' : 'run-show'}>
                        {isExpanded ? 'Hide' : 'Show'}
                    </Button>
                )}
            </div>
            <Fold isOpen={isExpanded}>
                {isExpanded && (
                    <div className="mt-3 space-y-3">
                        {run.isLive && (
                            <p className="text-[13px] text-muted" data-testid="run-live">
                                {run.latestActivity ?? (run.status === 'queued' ? 'Waiting for a free sandbox.' : 'Starting the check.')}
                            </p>
                        )}
                        {run.error !== null && (
                            <div data-testid="run-error">
                                <p className="text-[13px] font-medium text-body">Yak could not finish its check.</p>
                                <p className="mt-1 whitespace-pre-wrap break-words text-[13px] text-muted">{showDetails && run.errorDetails !== null ? run.errorDetails : run.error}</p>
                                {run.errorIsTruncated && (
                                    <button type="button" onClick={() => setShowDetails((value) => !value)} className="mt-1 text-[12px] text-accent-text hover:underline" data-testid="run-error-toggle">
                                        {showDetails ? 'Hide details' : 'Show details'}
                                    </button>
                                )}
                            </div>
                        )}
                        {run.findings === null && run.verdict !== null && <Prose html={run.verdict} className="text-[13px]" />}
                        {run.findings !== null && <FindingsBlock findings={run.findings} variant="table" />}
                        {!isEmbed && run.canRerun && (isFailed || run.status === 'cancelled') && (
                            <div>
                                <Button
                                    variant="secondary"
                                    pending={form.processing}
                                    onClick={() => form.post(rerunRun.url({ repoSlug: pr.repoSlug, prNumber: pr.number, task: run.id }), { preserveScroll: true })}
                                    data-testid="run-rerun"
                                >
                                    Re-run this check
                                </Button>
                            </div>
                        )}
                    </div>
                )}
            </Fold>
        </div>
    );
}

function Row({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex items-baseline justify-between gap-3 text-[12.5px]">
            <span className="text-muted">{label}</span>
            <span className="min-w-0 truncate text-right text-body">{children}</span>
        </div>
    );
}

function PanelGroup({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="space-y-2">
            <h3 className="text-[11px] font-medium uppercase tracking-wide text-faint">{title}</h3>
            {children}
        </section>
    );
}

function SidePanel({ panel }: { panel: PrReviewPullRequest }) {
    const stateTone = panel.state === 'open' ? 'ok' : panel.state === 'merged' ? 'accent' : 'neutral';
    const stateLabel = panel.state.charAt(0).toUpperCase() + panel.state.slice(1);

    return (
        <aside className="space-y-5 rounded-card border border-hair bg-panel p-4 shadow-card lg:self-start" data-testid="review-side-panel">
            <PanelGroup title="Details">
                <Row label="Repository">{panel.repository}</Row>
                {panel.author !== null && <Row label="Author">{panel.author}</Row>}
                <Row label="State">
                    <Badge tone={stateTone}>{stateLabel}</Badge>
                </Row>
                {panel.branch !== null && <Row label="Branch"><span className="font-mono">{panel.branch}</span></Row>}
                {panel.preview !== null && (
                    <Row label="Preview">
                        <StatusPill tone={panel.preview.tone as StatusPillTone} label={panel.preview.statusLabel} />
                    </Row>
                )}
            </PanelGroup>
            <PanelGroup title="Yak checks">
                <Row label="Runs">
                    {panel.runCount}
                    {panel.failedCount > 0 ? ` (${panel.failedCount} failed)` : ''}
                </Row>
                <Row label="Total cost">{formatCost(panel.totalCostUsd)}</Row>
                {panel.helpfulCount + panel.notHelpfulCount > 0 && (
                    <Row label="Reactions">
                        {panel.helpfulCount} helpful, {panel.notHelpfulCount} not
                    </Row>
                )}
            </PanelGroup>
            {(panel.thread !== null || panel.source !== null) && (
                <PanelGroup title="Related">
                    {panel.thread !== null && (
                        <Row label="Thread">
                            <Link href={showThread.url(panel.thread.id)} className="text-accent-text hover:underline">
                                {panel.thread.title}
                            </Link>
                        </Row>
                    )}
                    {panel.source !== null && (
                        <Row label="Issue">
                            <SourceLink source={panel.source} testId="review-source-link" />
                        </Row>
                    )}
                </PanelGroup>
            )}
        </aside>
    );
}

/** Yak fixes and replies only through a thread that holds the pull request: this says which, or offers to start one. */
function ThreadHoldCallout({ hold }: { hold: PullRequestThreadHold }) {
    if (hold.isHeld && hold.threadUrl === null) {
        return null;
    }

    return (
        <div className="flex flex-wrap items-center gap-3 border-b border-hair bg-info-soft px-4 py-3 text-[13px] sm:px-5" data-testid="thread-hold-callout" data-held={hold.isHeld}>
            <span className="min-w-0 flex-1 text-body">{hold.isHeld ? 'A thread holds this pull request.' : 'No thread holds this pull request.'}</span>
            {hold.isHeld && hold.threadUrl !== null && (
                <Link href={hold.threadUrl} className={linkButtonClass} data-testid="thread-hold-open">
                    Open thread
                </Link>
            )}
            {!hold.isHeld && hold.startUrl !== null && (
                <Link href={hold.startUrl} className={linkButtonClass} data-testid="thread-hold-start">
                    Work through this check in a thread
                </Link>
            )}
        </div>
    );
}

export default function ForPr({ pr, runs, pullRequest, description, modelLabels, actionRun, threadHold = null }: Props) {
    const form = useForm({});
    const isRerunPending = form.processing || actionRun?.status === 'pending';

    useLiveProps({ channel: pr.repositoryId === null ? null : `repository.${pr.repositoryId}`, props: ['actionRun', 'runs', 'pullRequest'], isWaiting: isWaitingOn([], [actionRun]) });
    // The phone's web view only reads: re-running a review calls GitHub and starts a paid run.
    const isEmbed = useEmbed() !== null;
    const [shownIds, setShownIds] = useState<Set<string>>(() => new Set(window.location.hash.startsWith('#run-') ? [window.location.hash.slice(5)] : []));
    const [logTarget, setLogTarget] = useState<RunLogTarget | null>(null);
    // A GitHub reaction that is still being posted: look again until it settles.
    const hasLiveRun = runs.some((run) => run.isLive || (run.findings?.comments ?? []).some((comment) => comment.finding?.github === 'pending'));
    const poll = usePoll(5000, { only: ['runs', 'pullRequest'] }, { autoStart: false });
    const hasRuns = runs.length > 0;

    useEffect(() => {
        if (hasLiveRun) {
            poll.start();
        } else {
            poll.stop();
        }

        return () => poll.stop();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [hasLiveRun]);

    useEffect(() => {
        const reveal = () => {
            if (!window.location.hash.startsWith('#run-')) {
                return;
            }
            const id = window.location.hash.slice(5);
            setShownIds((previous) => new Set(previous).add(id));
            requestAnimationFrame(() => document.getElementById(`run-${id}`)?.scrollIntoView({ block: 'start' }));
        };

        reveal();
        window.addEventListener('hashchange', reveal);

        return () => window.removeEventListener('hashchange', reveal);
    }, []);

    const rerunReview = () => {
        form.post(rerun.url({ repoSlug: pr.repoSlug, prNumber: pr.number }), { preserveScroll: true });
    };

    const rerunReviewRef = useRef(rerunReview);
    rerunReviewRef.current = rerunReview;

    const actions = useMemo<PaletteAction[]>(
        () => [
            { id: 'review-open-pull-request', label: 'Open the pull request on GitHub', keywords: ['pr', 'github', 'pull request'], hint: 'new window', href: pr.url, run: () => window.open(pr.url, '_blank', 'noopener') },
            { id: 'review-rerun', label: 'Re-run this check', keywords: ['check', 'review', 'again', 'retry'], run: () => rerunReviewRef.current() },
        ],
        [pr.url],
    );
    useCommandPaletteActions('This check', actions);

    return (
        <>
            <Head title={`${pr.repoSlug}#${pr.number}`} />
            {isEmbed ? (
                <div className="flex justify-end gap-2 border-b border-hair px-4 py-2" data-testid="embed-toolbar">
                    {pullRequest.preview !== null && (
                        <a href={pullRequest.preview.url} target="_blank" rel="noopener" className={linkButtonClass} data-testid="review-preview">
                            Preview
                        </a>
                    )}
                    <a href={pr.url} target="_blank" rel="noopener" className={linkButtonClass} data-testid="review-open-pr">
                        Open PR #{pr.number}
                        <ExternalLink size={11} aria-hidden />
                    </a>
                </div>
            ) : (
                <PageHeader
                    crumbs={settingsCrumbs('pr-reviews', `${pr.repoSlug} #${pr.number}`)}
                    actions={
                        <div className="flex items-center gap-2">
                            <Button variant="primary" pending={isRerunPending} onClick={rerunReview} data-testid="rerun-review">
                                {hasRuns ? 'Re-run check' : 'Check this pull request'}
                            </Button>
                            {pullRequest.preview !== null && (
                                <a href={pullRequest.preview.url} target="_blank" rel="noopener" className={linkButtonClass} data-testid="review-preview">
                                    Preview
                                </a>
                            )}
                            <a href={pr.url} target="_blank" rel="noopener" className={linkButtonClass} data-testid="review-open-pr">
                                Open PR #{pr.number}
                                <ExternalLink size={11} aria-hidden />
                            </a>
                        </div>
                    }
                />
            )}

            {!isEmbed && threadHold !== null && <ThreadHoldCallout hold={threadHold} />}
            {actionRun?.status === 'pending' && (
                <div className="border-b border-hair px-4 py-3 sm:px-5">
                    <PendingAction run={actionRun} status="Fetching the pull request from GitHub and queueing the check" />
                </div>
            )}
            {actionRun?.status === 'failed' && (
                <div className="border-b border-hair px-4 py-3 sm:px-5">
                    <JobFailure title="Could not re-run the check" message={actionRun.message} onRetry={isEmbed ? undefined : rerunReview} isRetrying={form.processing} />
                </div>
            )}

            <div className={cn(SETTINGS_COLUMN, 'pb-3 pt-6')}>
                <h1 className="truncate text-[18px] font-semibold text-body">{pr.title}</h1>
                <p className="mt-0.5 flex flex-wrap items-center gap-x-3 text-[12px] text-muted" data-testid="review-subline">
                    {pullRequest.author !== null && <span>opened by {pullRequest.author}</span>}
                    {pullRequest.branch !== null && <span className="font-mono">{pullRequest.branch}</span>}
                </p>
            </div>

            {description !== null && (
                <details className={cn(SETTINGS_COLUMN, 'group py-2')} data-testid="pr-description">
                    <summary className="flex cursor-pointer list-none items-center gap-1.5 text-[13px] font-medium text-body [&::-webkit-details-marker]:hidden" data-testid="pr-description-toggle">
                        <ChevronRight size={14} aria-hidden className="transition-transform group-open:rotate-90" />
                        Pull request description
                    </summary>
                    <Prose html={description} className="mt-2 text-[13px]" />
                </details>
            )}

            <div className="min-h-0 flex-1 overflow-auto">
                <div className={cn(SETTINGS_COLUMN, 'py-4')}>
                {runs[0]?.pipeline != null && (
                    <div className="mb-4">
                        <ReviewPipeline key={runs[0].id} pipeline={runs[0].pipeline} modelLabels={modelLabels} />
                    </div>
                )}
                <div className="grid grid-cols-[minmax(0,1fr)] gap-4 lg:grid-cols-[minmax(0,1fr)_300px]">
                    <div className="space-y-3" data-testid="review-runs">
                        {hasRuns ? (
                            runs.map((run, index) => (
                                <RunCard
                                    key={run.id}
                                    run={run}
                                    pr={pr}
                                    modelLabels={modelLabels}
                                    isNewest={index === 0}
                                    isShown={shownIds.has(run.id)}
                                    onToggle={() =>
                                        setShownIds((previous) => {
                                            const next = new Set(previous);
                                            if (!next.delete(run.id)) {
                                                next.add(run.id);
                                            }

                                            return next;
                                        })
                                    }
                                    onOpenLog={() => setLogTarget({ kind: 'url', id: run.logUrl, entryId: null, headline: `${run.scope === 'incremental' ? 'Incremental' : 'Full'} check at ${formatWhen(run.startedAt)}` })}
                                />
                            ))
                        ) : (
                            <div className="rounded-card border border-hair bg-panel px-5 py-12 text-center text-[13px] text-muted shadow-card" data-testid="review-empty">
                                <p>Yak has not checked this pull request.</p>
                                {!isEmbed && (
                                    <Button variant="primary" className="mt-4" pending={isRerunPending} onClick={rerunReview} data-testid="review-empty-button">
                                        Check this pull request
                                    </Button>
                                )}
                            </div>
                        )}
                    </div>
                    <SidePanel panel={pullRequest} />
                </div>
                </div>
            </div>
            <RunLogOverlay target={logTarget} runs={[...runs].reverse().map((run) => ({ target: { kind: 'url', id: run.logUrl, entryId: null, headline: `${run.scope === 'incremental' ? 'Incremental' : 'Full'} check at ${formatWhen(run.startedAt)}` }, meta: runLogMeta(run, modelLabels) }))} onSelectRun={setLogTarget} isLive={runs.some((run) => run.isLive && run.logUrl === logTarget?.id)} onClose={() => setLogTarget(null)} />
        </>
    );
}

ForPr.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
