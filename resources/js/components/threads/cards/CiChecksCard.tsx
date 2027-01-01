import { router, usePoll } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { Check, CheckCircle2, ChevronDown, Clock, ExternalLink, GitMerge, Loader2, MinusCircle, RefreshCw, TriangleAlert, Wrench, XCircle, type LucideIcon } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { Fold } from '@/components/Fold';
import { FetchedSection } from '@/components/async/FetchedSection';
import { JobFailure } from '@/components/async/JobFailure';
import { isStillWorking } from '@/components/async/asyncState';
import { PendingAction } from '@/components/async/PendingAction';
import { RUN_KIND, useRunOutcome, useThreadRun } from '@/components/threads/actions/threadActionRuns';
import { BranchGraph } from '@/components/threads/cards/BranchGraph';
import { causeOf, commitsBehind, syncState, type SyncState } from '@/components/threads/cards/ciCard';
import { cardDraftKey, useCardDraft } from '@/components/threads/cards/useCardDraft';
import { formatSeconds } from '@/lib/formatSeconds';
import { useRouterAction } from '@/lib/useRouterAction';
import { retry } from '@/routes/threads';
import { refresh, rerun, syncBranch } from '@/routes/threads/ci';
import { askToFix } from '@/threads/askToFix';
import { fixedElsewhereTitle } from '@/threads/reviewStatus';
import type { Fetched } from '@/types/async';
import type { ThreadActions, ThreadCiCheck, ThreadCiChecks } from '@/types/threads';

/** `1m 14s`, `42s` or `1h 5m` for a number of seconds, ticking to the second. */
function elapsed(seconds: number): string {
    const whole = Math.max(0, Math.floor(seconds));

    if (whole < 60) {
        return `${whole}s`;
    }

    return whole < 3600 ? `${Math.floor(whole / 60)}m ${whole % 60}s` : formatSeconds(whole);
}

function secondsSince(startedAt: string | null, now: number): number {
    return startedAt === null ? 0 : (now - Date.parse(startedAt)) / 1000;
}

function useNow(isTicking: boolean): number {
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        if (!isTicking) {
            return undefined;
        }
        const timer = window.setInterval(() => setNow(Date.now()), 1000);

        return () => window.clearInterval(timer);
    }, [isTicking]);

    return now;
}

function pullRequestNumber(url: string | null): string | null {
    return url?.match(/\/pull\/(\d+)/)?.[1] ?? null;
}

/** The surface of the card in every state. */
const CARD = 'overflow-hidden rounded-card border border-hair bg-panel shadow-card';

function checksUrl(ciChecks: ThreadCiChecks): string | null {
    return ciChecks.pullRequestUrl === null ? null : `${ciChecks.pullRequestUrl}/checks`;
}

const TICK_TONE: Record<ThreadCiCheck['status'], string> = { failed: 'bg-fail', running: 'bg-warn ci-stripes', passed: 'bg-ok', skipped: 'bg-hair-strong' };

/** One tick per CI job, failures first. Hovering a tick names its job. */
function JobTicks({ checks }: { checks: ThreadCiCheck[] }) {
    return (
        <span className={`flex h-3 ${checks.length > 40 ? 'gap-px' : 'gap-[3px]'}`} aria-hidden data-testid="ci-ticks">
            {checks.map((check, index) => <span key={`${check.name}-${index}`} title={check.name} className={`min-w-0 flex-1 rounded-[3px] transition-colors duration-300 ${TICK_TONE[check.status]}`} />)}
        </span>
    );
}

function CardHeader({ icon: Icon, tone, title, ciChecks, children }: { icon: LucideIcon; tone: string; title: string; ciChecks: ThreadCiChecks; children: ReactNode }) {
    const link = checksUrl(ciChecks);

    return (
        <div className="flex items-start gap-2.5 px-4 pt-3.5">
            <Icon className={`mt-0.5 size-4 shrink-0 ${tone}`} aria-hidden />
            <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                <h2 id="ci-title" className="text-[14.5px] font-semibold leading-snug">{title}</h2>
                {children}
            </div>
            {link !== null && <a href={link} target="_blank" rel="noreferrer" className="flex items-center gap-1 whitespace-nowrap text-[12.5px] text-accent-text hover:underline" aria-label={`Pull request #${pullRequestNumber(ciChecks.pullRequestUrl)} CI on GitHub`}>#{pullRequestNumber(ciChecks.pullRequestUrl)}<span className="max-sm:hidden"> on GitHub</span><ExternalLink className="size-3" aria-hidden /></a>}
        </div>
    );
}

/** The ticks and their counts, which open the list of jobs. */
function JobsToggle({ checks, summary, isOpen, onToggle, testId, panelId }: { checks: ThreadCiCheck[]; summary: string; isOpen: boolean; onToggle: (() => void) | null; testId: string; panelId: string }) {
    const content = (
        <>
            <JobTicks checks={checks} />
            <span className="flex items-center justify-between gap-2 text-[12.5px] tabular-nums text-muted group-hover:text-body">
                <span data-testid="ci-summary">{summary}</span>
                {onToggle !== null && <ChevronDown className={`size-3.5 shrink-0 transition-transform motion-reduce:transition-none ${isOpen ? 'rotate-180' : ''}`} aria-hidden />}
            </span>
        </>
    );

    return onToggle === null
        ? <div className="flex flex-col gap-2 px-4 py-3">{content}</div>
        : <button type="button" className="group flex w-full flex-col gap-2 px-4 py-3 text-left focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-accent" aria-expanded={isOpen} aria-controls={panelId} onClick={onToggle} data-testid={testId}>{content}</button>;
}

function DefaultBranchPill({ check, defaultBranch }: { check: ThreadCiCheck; defaultBranch: string }) {
    if (check.alsoFailsOnDefaultBranch === null) {
        return null;
    }

    return (
        <span className={`whitespace-nowrap rounded-full px-2 py-0.5 text-[11.5px] font-medium ${check.alsoFailsOnDefaultBranch ? 'bg-warn-soft text-warn' : 'bg-panel-2 text-muted'}`}>
            {check.alsoFailsOnDefaultBranch ? `Also fails on ${defaultBranch}` : `Passes on ${defaultBranch}`}
        </span>
    );
}

function FinishedRow({ check }: { check: ThreadCiCheck }) {
    const Icon = check.status === 'passed' ? CheckCircle2 : check.status === 'skipped' ? MinusCircle : XCircle;
    const tone = check.status === 'passed' ? 'text-ok' : check.status === 'skipped' ? 'text-muted' : 'text-fail';

    return (
        <div className="flex items-center gap-2.5" data-testid="ci-check-row" data-status={check.status}>
            <Icon className={`size-4 shrink-0 ${tone}`} aria-label={check.status} role="img" />
            <span className="min-w-0 flex-1 truncate text-[13px]">{check.name}</span>
            {check.durationSeconds !== null && <span className="text-[12px] tabular-nums text-muted">{formatSeconds(check.durationSeconds)}</span>}
            {check.url !== null && <a href={check.url} target="_blank" rel="noreferrer" className="text-[12.5px] text-accent-text hover:underline">Details</a>}
        </div>
    );
}

function RunningRow({ check, now }: { check: ThreadCiCheck; now: number }) {
    return (
        <div className="flex items-center gap-2.5" data-testid="ci-check-row" data-status="running">
            <span className="relative flex size-2.5 shrink-0 items-center justify-center ci-pulse" aria-hidden>
                <span className="relative size-2.5 rounded-full bg-warn" />
            </span>
            <span className="min-w-0 flex-1 truncate text-[13px]">{check.name}</span>
            <span className="text-[12px] tabular-nums text-muted">{elapsed(secondsSince(check.startedAt, now))}</span>
            {check.url !== null && <a href={check.url} target="_blank" rel="noreferrer" className="text-[12.5px] text-accent-text hover:underline">Details</a>}
        </div>
    );
}

const COLLAPSED_KEY = 'yak.ci-checks.collapsed';

/** Windows shorter than this start with the running checks folded to one row. */
const SHORT_WINDOW_QUERY = '(max-height: 899px)';

/** Whether the running checks list is folded: the viewer's last choice, else folded on a short window. Storage is a convenience, so it falls back to the window height. */
function useRunningChecksCollapsed(): [boolean, () => void] {
    const [isCollapsed, setIsCollapsed] = useState(() => {
        try {
            const stored = window.localStorage.getItem(COLLAPSED_KEY);

            if (stored !== null) {
                return stored === '1';
            }
        } catch {
            // Without storage the window height decides.
        }

        return window.matchMedia(SHORT_WINDOW_QUERY).matches;
    });

    const toggle = () => setIsCollapsed((collapsed) => {
        try {
            window.localStorage.setItem(COLLAPSED_KEY, collapsed ? '0' : '1');
        } catch {
            // The card still toggles without storage; it just opens again next time.
        }

        return !collapsed;
    });

    return [isCollapsed, toggle];
}

function RunningCard({ ciChecks, isUnreachable = false }: { ciChecks: ThreadCiChecks; isUnreachable?: boolean }) {
    const now = useNow(!isUnreachable);
    const syncRun = useThreadRun(RUN_KIND.syncBranch);
    const [isCollapsed, toggleCollapsed] = useRunningChecksCollapsed();
    const [isSettledShown, setIsSettledShown] = useState(false);
    const { counts } = ciChecks;
    const active = ciChecks.checks.filter((check) => check.status === 'running' || check.status === 'failed');
    const settled = ciChecks.checks.filter((check) => check.status !== 'running' && check.status !== 'failed');
    const startedAt = ciChecks.checks.map((check) => check.startedAt).filter((value): value is string => value !== null).sort()[0] ?? null;
    const summary = [`${counts.passed} of ${ciChecks.checks.length} passed`, `${counts.running} running`, counts.failing > 0 ? `${counts.failing} failed` : null, counts.skipped > 0 ? `${counts.skipped} skipped` : null].filter(Boolean).join(', ');
    const settledSummary = [counts.passed > 0 ? `${counts.passed} passed` : null, counts.skipped > 0 ? `${counts.skipped} skipped` : null].filter(Boolean).join(', ');
    const isAfterSync = syncRun?.status === 'done';

    return (
        <section className={`${CARD}${isUnreachable ? ' opacity-70 grayscale' : ''}`} data-unreachable={isUnreachable} aria-labelledby="ci-title" data-testid="card-ci-checks" data-state="running">
            <CardHeader icon={Loader2} tone={`text-warn ${isUnreachable ? '' : 'animate-spin motion-reduce:animate-none'}`} title={isAfterSync ? 'CI runs again' : 'CI is running'} ciChecks={ciChecks}>
                <p className="text-[13px] leading-normal tabular-nums text-muted" data-testid="ci-subtitle">
                    {[isAfterSync ? `With ${ciChecks.baseBranch} merged in.` : null, startedAt !== null ? `Started ${elapsed(secondsSince(startedAt, now))} ago.` : 'Waiting for the first job to start.'].filter(Boolean).join(' ')}
                </p>
            </CardHeader>
            <JobsToggle checks={ciChecks.checks} summary={summary} isOpen={!isCollapsed} onToggle={toggleCollapsed} testId="ci-checks-toggle" panelId="ci-checks-list" />
            <Fold isOpen={!isCollapsed} id="ci-checks-list">
                <div className="flex flex-col gap-2 border-t border-hair px-4 py-3">
                    {active.map((check) => (check.status === 'running' ? <RunningRow key={check.name} check={check} now={now} /> : <FinishedRow key={check.name} check={check} />))}
                    {settled.length > 0 && (
                        <button type="button" className="flex items-center gap-2.5 text-left text-[13px] text-muted hover:text-body" aria-expanded={isSettledShown} onClick={() => setIsSettledShown((shown) => !shown)} data-testid="ci-settled-toggle">
                            <Check className="size-4 shrink-0 text-ok" aria-hidden />
                            <span className="min-w-0 flex-1 truncate">{settled.map((check) => check.name).join(', ')}</span>
                            <span className="whitespace-nowrap text-[12.5px] text-accent-text">{settledSummary}</span>
                        </button>
                    )}
                    <Fold isOpen={isSettledShown}>
                        <div className="flex flex-col gap-2">
                            {settled.map((check) => <FinishedRow key={check.name} check={check} />)}
                        </div>
                    </Fold>
                </div>
            </Fold>
        </section>
    );
}

/** The row that says how far the branch is behind, with the next step of a sync in the same place through every state. */
function SyncRow({ state, ciChecks, message, isSlow, isBusy, isStarting, isAsking, onSync, onResolve }: { state: Exclude<SyncState, null>; ciChecks: ThreadCiChecks; message: string | null; isSlow: boolean; isBusy: boolean; isStarting: boolean; isAsking: boolean; onSync: () => void; onResolve: () => void }) {
    const { baseBranch, behindBy, conflictFix } = ciChecks;
    const [title, detail] = {
        behind: [commitsBehind(behindBy ?? 0, baseBranch), `The fix may already be on ${baseBranch}. Syncing merges it in and runs CI again.`],
        syncing: [`Merging ${baseBranch} into this branch`, `${isSlow ? 'Still working. ' : ''}GitHub makes one merge commit. Your commits stay as they are.`],
        synced: [`Synced with ${baseBranch}`, 'CI starts on the new commit in a moment.'],
        conflict: [`This branch conflicts with ${baseBranch}`, conflictFix !== null ? 'Nothing changed. Yak can resolve the conflicts in this thread.' : `Nothing changed. Merge ${baseBranch} into the branch yourself, or ask Yak to do it below.`],
        resolving: ['Yak resolves the conflicts', 'It starts here in the thread as soon as the branch is free.'],
        failed: [`Could not sync with ${baseBranch}`, message ?? 'Nothing changed.'],
    }[state];

    return (
        <div className="flex min-h-19 items-center gap-4 border-t border-hair bg-panel-2 px-4 py-3 max-sm:flex-col max-sm:items-stretch" data-testid="ci-sync" data-state={state}>
            <BranchGraph state={state} behindBy={behindBy} />
            <div className="min-w-0 flex-1" role="status">
                <p className="text-[13.5px] font-semibold wrap-anywhere">{title}</p>
                <p className="text-[12.5px] leading-normal text-muted wrap-anywhere">{detail}</p>
            </div>
            {(state === 'behind' || state === 'syncing' || state === 'failed') && (
                <Button variant="primary" className="max-sm:h-11 max-sm:w-full" icon={<GitMerge size={13} />} pending={state === 'syncing' || isStarting} pendingLabel="Syncing…" disabled={isBusy || state === 'syncing'} onClick={onSync} data-testid="ci-sync-branch">
                    {state === 'failed' ? 'Try again' : `Sync with ${baseBranch.length > 24 ? 'base branch' : baseBranch}`}
                </Button>
            )}
            {state === 'conflict' && conflictFix !== null && (
                <Button variant="primary" className="max-sm:h-11 max-sm:w-full" icon={<Wrench size={13} />} pending={isAsking} pendingLabel="Asking…" disabled={isBusy || isAsking} onClick={onResolve} data-testid="ci-resolve-conflicts">
                    Let Yak resolve them
                </Button>
            )}
            {state === 'synced' && <Check className="size-5 shrink-0 text-ok max-sm:hidden" aria-hidden />}
        </div>
    );
}

function FinishedCard({ threadId, ciChecks, actions, onShowLog }: { threadId: string; ciChecks: ThreadCiChecks; actions: ThreadActions; onShowLog: (() => void) | null }) {
    const action = useRouterAction();
    const rerunRun = useThreadRun(RUN_KIND.rerunChecks);
    const retryRun = useThreadRun(RUN_KIND.retry);
    const syncRun = useThreadRun(RUN_KIND.syncBranch);
    const sync = syncState(ciChecks, syncRun);
    const now = useNow(sync === 'syncing');
    const isRerunning = rerunRun?.status === 'pending';
    const isRetrying = retryRun?.status === 'pending';
    const [error, setError] = useCardDraft<string | null>(cardDraftKey(threadId, 'ci_checks', 'error'), null);
    const [isQueuedAgain, setIsQueuedAgain] = useState(false);
    useRunOutcome(rerunRun, () => setIsQueuedAgain(true));
    const [isPassedShown, setIsPassedShown] = useState(false);
    const [isAsking, setIsAsking] = useState(false);
    const { counts, diagnosis, defaultBranch } = ciChecks;
    const failing = ciChecks.checks.filter((check) => check.status === 'failed');
    const settled = ciChecks.checks.filter((check) => check.status !== 'failed');
    const { fix } = ciChecks;
    const isShared = fix !== null || ciChecks.sharedWithDefaultBranch;
    const wait = fix === null ? ciChecks.defaultBranchWait : null;
    const names = failing.length === 1 ? failing[0].name : `${failing.length} CI jobs`;
    const title = fix !== null ? fixedElsewhereTitle([fix]) : wait !== null ? `Waiting for ${defaultBranch}` : isShared ? 'CI is red, but not because of this change' : `${failing.length} of ${ciChecks.checks.length} CI ${ciChecks.checks.length === 1 ? 'job' : 'jobs'} failed`;
    const subtitle = fix !== null
        ? fix.state === 'merged' ? 'The fix merged, so CI runs again with it.' : `${names} ${failing.length === 1 ? 'fails' : 'fail'} on other branches too.${fix.isAwaited ? ' Yak updates this branch when the fix merges.' : ''}`
        : wait !== null
        ? `${names} ${failing.length === 1 ? 'fails' : 'fail'} on ${defaultBranch} too, so this change did not cause ${failing.length === 1 ? 'it' : 'them'}. Yak updates the branch from ${defaultBranch} and re-runs CI as soon as ${failing.length === 1 ? 'it passes' : 'they pass'} there.`
        : isShared
        ? `${names} ${failing.length === 1 ? 'fails' : 'fail'} on ${defaultBranch} too, so Yak left the branch as it is.${ciChecks.pullRequestUrl !== null ? ' The pull request is ready for review.' : ''}`
        : sync === 'synced' ? 'These are the results from before the sync.' : causeOf(ciChecks);
    const Icon = wait !== null || fix?.isAwaited === true ? Clock : isShared ? TriangleAlert : XCircle;
    const isSyncLeading = sync === 'behind' || sync === 'syncing' || sync === 'failed' || sync === 'resolving' || (sync === 'conflict' && ciChecks.conflictFix !== null);
    const isBusy = action.busy || isRetrying || isRerunning || isAsking || sync === 'syncing' || sync === 'resolving';
    const hasActions = sync !== 'synced' && (fix?.url != null || actions.canRetry || ciChecks.canRerun || onShowLog !== null);

    const run = (key: string, url: string, fallback: string) =>
        action.run(key, 'post', url, {}, {
            onStart: () => setError(null),
            onError: (errors) => setError(Object.values(errors)[0] ?? fallback),
        });

    const resolveConflicts = () => {
        if (ciChecks.conflictFix === null) {
            return;
        }

        setError(null);
        setIsAsking(true);
        void askToFix(threadId, ciChecks.conflictFix.rowId)
            .then(() => router.reload({ onFinish: () => setIsAsking(false) }))
            .catch((caught: unknown) => {
                setIsAsking(false);
                setError(caught instanceof Error && caught.message !== '' ? caught.message : 'Yak could not be asked. Try again.');
            });
    };

    return (
        <section className={CARD} aria-labelledby="ci-title" data-testid="card-ci-checks" data-state="failed" data-shared={isShared} data-waiting={wait !== null}>
            <CardHeader icon={Icon} tone={isShared ? 'text-warn' : 'text-fail'} title={title} ciChecks={ciChecks}>
                <p className="text-[13px] leading-normal text-muted" data-testid="ci-subtitle">{subtitle}</p>
                {wait !== null && (
                    <p className="text-[12.5px] text-muted" data-testid="ci-wait">
                        Waiting since {new Date(wait.since).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}. Yak stops waiting after {wait.limitHours} hours.
                    </p>
                )}
            </CardHeader>

            <JobsToggle
                checks={ciChecks.checks}
                summary={[`${counts.failing} failed`, `${counts.passed} passed`, counts.skipped > 0 ? `${counts.skipped} skipped` : null].filter(Boolean).join(', ')}
                isOpen={isPassedShown}
                onToggle={settled.length > 0 ? () => setIsPassedShown((shown) => !shown) : null}
                testId="ci-passed-toggle"
                panelId="ci-passed-list"
            />
            <Fold isOpen={isPassedShown} id="ci-passed-list">
                <div className="grid grid-cols-2 gap-x-6 gap-y-2 px-4 pb-3.5 max-sm:grid-cols-1">
                    {settled.map((check) => <FinishedRow key={check.name} check={check} />)}
                </div>
            </Fold>

            <div className="flex flex-col gap-2.5 border-t border-hair px-4 py-3">
                {failing.map((check) => (
                    <div key={check.name} className="flex items-start gap-2.5 max-sm:flex-wrap" data-testid="ci-check-row" data-status="failed">
                        <XCircle className="mt-0.5 size-4 shrink-0 text-fail" role="img" aria-label="Failed" />
                        <div className="min-w-0 flex-1 max-sm:basis-[80%]">
                            <span className="text-[13.5px] font-medium wrap-anywhere">{check.name}</span>{' '}
                            <span className="text-[12.5px] text-muted wrap-anywhere">{check.durationSeconds !== null ? `failed after ${formatSeconds(check.durationSeconds)}` : 'failed'}{check.title !== null && `: ${check.title}`}</span>
                        </div>
                        <div className="flex shrink-0 items-center gap-2.5 max-sm:pl-6.5">
                            <DefaultBranchPill check={check} defaultBranch={defaultBranch} />
                            {check.url !== null && <a href={check.url} target="_blank" rel="noreferrer" className="whitespace-nowrap text-[12.5px] text-accent-text hover:underline" aria-label={`Details of ${check.name} on GitHub`}>Details</a>}
                        </div>
                    </div>
                ))}

                {diagnosis !== null && (
                    <div className="flex max-w-[75ch] flex-col gap-1 pl-6.5 text-[13px] leading-relaxed" data-testid="ci-diagnosis">
                        <p>{diagnosis.why}</p>
                        {diagnosis.next !== '' && <p className="text-muted">{diagnosis.next}</p>}
                    </div>
                )}
            </div>

            {sync !== null && (
                <SyncRow
                    state={sync}
                    ciChecks={ciChecks}
                    message={syncRun?.message ?? null}
                    isSlow={syncRun !== null && isStillWorking(syncRun, now)}
                    isBusy={isBusy}
                    isStarting={action.isPending('sync')}
                    isAsking={isAsking}
                    onSync={() => run('sync', syncBranch.url(threadId), 'Yak could not start the sync. Try again.')}
                    onResolve={resolveConflicts}
                />
            )}

            {hasActions && (
                <div className="flex flex-col gap-3 border-t border-hair px-4 py-3">
                    {isRerunning && <PendingAction run={rerunRun} status="Asking GitHub to re-run the failed CI" />}
                    {isRetrying && retryRun !== null && <PendingAction run={retryRun} status="Starting Yak on the fix" />}
                    {!isRerunning && isQueuedAgain && rerunRun?.status === 'done' && <p className="text-[12.5px] text-ok" role="status" data-testid="ci-queued-again">Queued again. CI updates here as GitHub runs it.</p>}
                    {rerunRun?.status === 'failed' && !isRerunning && (
                        <JobFailure title="Could not re-run CI" message={rerunRun.message} onRetry={() => run('rerun', rerun.url(threadId), 'GitHub could not re-run CI. Try again.')} isRetrying={action.isPending('rerun')} />
                    )}
                    {retryRun?.status === 'failed' && !isRetrying && (
                        <JobFailure title="Yak could not start the fix" message={retryRun.message} onRetry={() => run('retry', retry.url(threadId), 'Yak could not retry. Try again.')} isRetrying={action.isPending('retry')} />
                    )}
                    {error !== null && <p role="alert" id="ci-error" className="rounded-control bg-fail-soft px-3 py-2 text-[13px]" data-testid="ci-error">{error}</p>}
                    <div className="flex flex-wrap gap-2 max-sm:flex-col">
                        {fix !== null && fix.url !== null && (
                            <Button variant="primary" className="max-sm:h-11 max-sm:w-full" onClick={() => (fix.number === null ? router.visit(fix.url ?? '') : window.open(fix.url ?? '', '_blank', 'noopener'))} data-testid="ci-open-fix">
                                {fix.number === null ? 'Open thread' : `Open #${fix.number}`}
                            </Button>
                        )}
                        {!isShared && actions.canRetry && (
                            <Button variant={isSyncLeading ? undefined : 'primary'} className="max-sm:h-11 max-sm:w-full" icon={<Wrench size={13} />} pending={action.isPending('retry') || isRetrying} pendingLabel="Starting…" disabled={isBusy} onClick={() => run('retry', retry.url(threadId), 'Yak could not retry. Try again.')} aria-describedby={error !== null ? 'ci-error' : undefined} data-testid="ci-retry">
                                Let Yak fix it
                            </Button>
                        )}
                        {ciChecks.canRerun && (
                            <Button variant={isShared && wait === null && fix === null ? 'primary' : undefined} className="max-sm:h-11 max-sm:w-full" icon={<RefreshCw size={13} />} pending={action.isPending('rerun') || isRerunning} pendingLabel="Re-running…" disabled={isBusy} onClick={() => run('rerun', rerun.url(threadId), 'GitHub could not re-run CI. Try again.')} aria-describedby={error !== null ? 'ci-error' : undefined} data-testid="ci-rerun">
                                Re-run failed CI
                            </Button>
                        )}
                        {isShared && actions.canRetry && (
                            <Button className="max-sm:h-11 max-sm:w-full" icon={<Wrench size={13} />} pending={action.isPending('retry') || isRetrying} pendingLabel="Starting…" disabled={isBusy} onClick={() => run('retry', retry.url(threadId), 'Yak could not retry. Try again.')} data-testid="ci-retry">
                                Let Yak fix it anyway
                            </Button>
                        )}
                        {onShowLog !== null && (
                            <Button className="max-sm:h-11 max-sm:w-full" onClick={onShowLog} data-testid="ci-show-log">Show the failing step</Button>
                        )}
                    </div>
                </div>
            )}
        </section>
    );
}

const CHECKS_POLL_MS = 3_000;

function ChecksSkeleton() {
    return (
        <div className="flex flex-col gap-2.5 rounded-card border border-hair bg-panel px-4 py-4 shadow-card" data-testid="ci-checks-skeleton" aria-hidden>
            {[0, 1, 2].map((row) => (
                <div key={row} className="flex items-center gap-2.5">
                    <span className="size-4 shrink-0 animate-pulse rounded-full bg-hair-strong motion-reduce:animate-none" />
                    <span className="h-3 flex-1 animate-pulse rounded bg-hair-strong motion-reduce:animate-none" style={{ maxWidth: `${70 - row * 15}%` }} />
                </div>
            ))}
        </div>
    );
}

/** The GitHub checks behind a thread that waits on or stopped at CI: running, red because of the branch, or red on the default branch too. */
export function CiChecksCard({ threadId, ciChecks, actions, onShowLog }: { threadId: string; ciChecks: Fetched<ThreadCiChecks>; actions: ThreadActions; onShowLog: (() => void) | null }) {
    const isRunning = ciChecks.data?.state === 'running';
    const isSynced = ciChecks.data?.isSynced === true;
    const isReading = ciChecks.state === 'loading' || ciChecks.state === 'refreshing';
    const poll = usePoll(isReading ? CHECKS_POLL_MS : 10_000, { only: ['ciChecks', 'card', 'stopped', 'actions'] }, { autoStart: false });

    // A re-run or a sync turns a finished card back into a running one, and a background read lands on its own, so polling follows the state, not the first render.
    useEffect(() => {
        if (!isRunning && !isSynced && !isReading) {
            return undefined;
        }

        poll.start();

        return poll.stop;
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- usePoll returns a new object every render; its start and stop are stable
    }, [isRunning, isSynced, isReading]);

    return (
        <FetchedSection
            fetched={ciChecks}
            label="Reading CI from GitHub"
            source="GitHub"
            testId="ci-checks-fetched"
            skeleton={<ChecksSkeleton />}
            onRetry={() => router.post(refresh.url(threadId), {}, { preserveScroll: true, only: ['ciChecks'] })}
        >
            {(checks) => (checks.state === 'running'
                ? <RunningCard ciChecks={checks} isUnreachable={ciChecks.state === 'unreachable'} />
                : <FinishedCard threadId={threadId} ciChecks={checks} actions={actions} onShowLog={onShowLog} />)}
        </FetchedSection>
    );
}
