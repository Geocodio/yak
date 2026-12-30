import { toast } from '@geocodio/console-ui';
import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { PHONE_PULL_REQUEST_MENU } from '@/components/threads/header/pullRequestFamily';
import { csrfToken } from '@/lib/csrfToken';
import { fireMergeConfetti, originOf, type ConfettiOrigin } from '@/lib/mergeConfetti';
import { leaveEndedThread } from '@/lib/threadLifecycle';
import { draft, fix, merge, mergeAll, ready, requestReview, show, updateBranch } from '@/routes/threads/pull-requests';
import { useJson } from '@/threads/panels/useJson';
import type { ActionRun } from '@/types/async';
import type { MergeAllResult, MergeMethod, MergeResult, PullRequestActionKind, PullRequestRow, ThreadPullRequestsData } from '@/types/thread-pull-requests';
import type { ThreadData } from '@/types/threads';
import { armMerge } from './armedMergeRequests';
import { MergeDialogs } from './MergeDialogs';
import { dialogFor, earlierOpen, intentKey, isResumable, isStillStopped, newlyMerged, parseIntent, stoppedDialog, stoppedReason, withLook, type MergeDialog } from './mergeFlow';

const IDLE_POLL_MILLISECONDS = 10_000;
const BUSY_POLL_MILLISECONDS = 2_000;
/** While a run on one pull request that this browser started is pending: its end (the confetti, a dialog) shows within a moment. A merge of several takes longer, and its list costs the server more. */
const STARTED_POLL_MILLISECONDS = 750;
/** How long a resumed action waits for GitHub to finish connecting before it gives up. */
const CONNECT_WAIT_MILLISECONDS = 30_000;

/** What is on screen over the page: one dialog about one pull request. */
export type OpenDialog = { kind: MergeDialog | 'out_of_order'; rowId: number; result: MergeResult | null; method: MergeMethod | null; keepsOpen?: boolean | null; /** Every look at the pull request since the dialog's result, oldest first. */ seen: PullRequestRow[]; action?: PullRequestActionKind | 'merge-all' };

type Started =
    | { runId: number; type: 'merge'; rowId: number; origin: ConfettiOrigin | null; chain: number[]; method: MergeMethod | null; keepsOpen: boolean | null; isHandled: boolean }
    | { runId: number; type: 'merge-all'; rowIds: number[]; origin: ConfettiOrigin | null; keepsOpen: boolean | null; isHandled: boolean }
    | { runId: number; type: 'change'; rowId: number; action: Exclude<PullRequestActionKind, 'merge'>; isHandled: boolean };

type MergeOptions = { method: MergeMethod | null; /** What the person chose for the thread after the merge; left out, Claude's word decides. */ keepsOpen?: boolean | null; bypass?: boolean; force?: boolean; trigger?: Element | null; chain?: number[]; isResumed?: boolean };

/** A merge of several that this browser started and that could not go on. */
export type StoppedMerge = { number: number | null; merged: number[]; reason: string; dialog: OpenDialog };

/** The people picker that is open, by the button it hangs on; at most one is. */
export type Assigning = { place: string; isSending: boolean; problem: string | null };

/** What an action on GitHub needs to know of a pull request, also before the menu's data is there. */
export type PullRequestTarget = Pick<PullRequestRow, 'rowId' | 'number' | 'headSha'>;

export type PullRequestFlow = {
    thread: ThreadData;
    data: ThreadPullRequestsData | null;
    /** The data is read again and again, while something on screen or a run needs it; otherwise it is as old as the last look. */
    isLive: boolean;
    isLoading: boolean;
    error: string | null;
    reload: () => void;
    /** The menu of this button is open; at most one is. */
    openMenu: string | null;
    setOpenMenu: (id: string | null) => void;
    dialog: OpenDialog | null;
    closeDialog: () => void;
    /** A merge that has been sent or is running for this pull request, by anyone. */
    isMerging: (row: PullRequestRow) => boolean;
    isChanging: (row: Pick<PullRequestRow, 'rowId' | 'actionRuns'>, action: Exclude<PullRequestActionKind, 'merge'>) => boolean;
    isMergingAll: boolean;
    /** How far the merge of several is that this browser started; null when none runs. */
    mergeAllProgress: { text: string; merged: number; total: number } | null;
    stoppedMerge: StoppedMerge | null;
    showStoppedMerge: () => void;
    /** Click on Merge: asks for a token or the order first when it must, then sends the merge. */
    requestMerge: (row: PullRequestRow, options: MergeOptions) => void;
    /** Skips the order question: the person said merge it anyway. */
    startMerge: (row: PullRequestRow, options: MergeOptions) => void;
    requestMergeAll: (rows: PullRequestRow[], method: MergeMethod | null, trigger: Element | null, keepsOpen: boolean | null) => void;
    assigning: Assigning | null;
    openAssign: (place: string | null) => void;
    /** Asks people for a review and takes other requests back; the picker stays open until GitHub has answered. */
    assign: (row: PullRequestTarget, reviewers: string[], removed: string[]) => void;
    change: (row: PullRequestTarget, action: Exclude<PullRequestActionKind, 'merge'>, body?: Record<string, unknown>) => void;
    askToFix: (row: PullRequestTarget) => void;
    isAsked: (row: PullRequestTarget) => boolean;
    continueWithGitHub: (row: PullRequestRow | null, method: MergeMethod | null) => void;
    /** "Merge when ready": arms a merge of the commit the menu shows, or asks for a token first. */
    armMerge: (row: PullRequestRow, method: MergeMethod | null, tellsOnly?: boolean, keepsOpen?: boolean | null) => void;
    isArming: (row: PullRequestRow) => boolean;
};

const FlowContext = createContext<PullRequestFlow | null>(null);

export function usePullRequestFlow(): PullRequestFlow {
    const flow = useContext(FlowContext);

    if (flow === null) {
        throw new Error('usePullRequestFlow needs a PullRequestFlowProvider.');
    }

    return flow;
}

/** A fix is asked for one commit: after a push the button is there again. */
const askedKey = (row: PullRequestTarget): string => `${row.rowId}@${row.headSha}`;

/** The run of one kind that the pull request has, read by key: the server sends `[]` when none ran lately. */
export function runOf<Key extends PullRequestActionKind>(row: Pick<PullRequestRow, 'actionRuns'>, key: Key) {
    return Array.isArray(row.actionRuns) ? undefined : row.actionRuns[key];
}

/** Sent only when the person chose; the server otherwise follows Claude's word. */
const keepOpenField = (keepsOpen: boolean | null): { keep_open?: boolean } => (keepsOpen === null ? {} : { keep_open: keepsOpen });

async function post(url: string, body: unknown): Promise<ActionRun> {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrfToken() },
        body: JSON.stringify(body),
    });

    if (!response.ok) {
        const failure = (await response.json().catch(() => null)) as { message?: string } | null;

        throw new Error(failure?.message ?? 'Try again in a moment.');
    }

    return (await response.json()) as ActionRun;
}

function readIntent(threadId: string) {
    try {
        return parseIntent(window.sessionStorage.getItem(intentKey(threadId)));
    } catch {
        return null;
    }
}

function clearIntent(threadId: string): void {
    try {
        window.sessionStorage.removeItem(intentKey(threadId));
    } catch {
        // Storage can be off; the merge then waits for another click.
    }
}

/**
 * Everything the PR menu and its dialogs share: the menu's data, the runs this browser started, and the dialog a
 * finished run opens. One instance serves every button of the header, so a dialog never opens twice.
 */
export function PullRequestFlowProvider({ thread, links, children }: { thread: ThreadData; links: { url: string; state: string }[]; children: ReactNode }) {
    const [openMenu, setOpenMenu] = useState<string | null>(null);
    const [started, setStarted] = useState<Started[]>([]);
    const [dialog, setDialog] = useState<OpenDialog | null>(null);
    const [stoppedMerge, setStoppedMerge] = useState<StoppedMerge | null>(null);
    const [asked, setAsked] = useState<string[]>([]);
    const [assigning, setAssigning] = useState<Assigning | null>(null);
    const [arming, setArming] = useState<number[]>([]);
    const [resume, setResume] = useState(() => (typeof window === 'undefined' ? null : readIntent(thread.id)));
    const hasPending = started.some((entry) => !entry.isHandled);
    const hasPendingSingle = started.some((entry) => !entry.isHandled && entry.type !== 'merge-all');
    const isEnabled = openMenu !== null || assigning !== null || dialog !== null || hasPending || resume !== null || stoppedMerge !== null;
    const { data, isLoading, error, reload } = useJson<ThreadPullRequestsData>(show.url(thread.id), isEnabled);
    const hasPendingRun = hasPending || (data?.pullRequests.some((row) => Object.values(Array.isArray(row.actionRuns) ? {} : row.actionRuns).some((run) => run?.status === 'pending')) ?? false) || data?.mergeAllRun?.status === 'pending';
    const rowsRef = useRef<PullRequestRow[]>([]);
    rowsRef.current = data?.pullRequests ?? [];
    const linksKey = JSON.stringify(links.map(({ url, state }) => ({ url, state })));

    // A pull request that merges or closes elsewhere changes its link, not the thread's last activity.
    useEffect(() => {
        if (isEnabled) {
            reload();
        }
    }, [thread.lastActivityAt, linksKey, isEnabled, reload]);

    useEffect(() => {
        if (!isEnabled) {
            return undefined;
        }

        const interval = setInterval(() => document.visibilityState === 'visible' && reload(), hasPendingSingle ? STARTED_POLL_MILLISECONDS : hasPendingRun || dialog !== null || resume !== null ? BUSY_POLL_MILLISECONDS : IDLE_POLL_MILLISECONDS);

        return () => clearInterval(interval);
    }, [isEnabled, hasPendingSingle, hasPendingRun, dialog, resume, reload]);

    const track = useCallback((entry: Started) => {
        setStarted((previous) => [...previous.filter((candidate) => candidate.runId !== entry.runId), entry]);
        reload();
    }, [reload]);

    const fail = (title: string) => (caught: unknown) => toast.error(title, { description: caught instanceof Error ? caught.message : 'Try again in a moment.' });

    const startMerge = useCallback((row: PullRequestRow, { method, keepsOpen = null, bypass = false, force = false, trigger = null, chain = [] }: MergeOptions) => {
        if (row.headSha === null) {
            return;
        }

        const origin = originOf(trigger);
        post(merge.url({ thread: thread.id, row: row.rowId }), { head_sha: row.headSha, ...(method === null ? {} : { method }), ...(bypass ? { bypass: true } : {}), ...(force ? { force: true } : {}), ...keepOpenField(keepsOpen) })
            .then((run) => track({ runId: run.id, type: 'merge', rowId: row.rowId, origin, chain, method, keepsOpen, isHandled: false }))
            .catch(fail('Could not start the merge'));
        setDialog(null);
    }, [thread.id, track]);

    const requestMerge = useCallback((row: PullRequestRow, options: MergeOptions) => {
        if (row.headSha === null || data === null) {
            return;
        }

        const rows = data.pullRequests;
        const earlier = earlierOpen(rows, row.rowId);

        if (!data.hasGitHubToken) {
            setOpenMenu(null);
            setDialog({ kind: 'no_token', rowId: row.rowId, result: null, method: options.method, keepsOpen: options.keepsOpen, seen: [], action: 'merge' });

            return;
        }

        if (earlier.length > 0 && !options.isResumed) {
            setOpenMenu(null);
            setDialog({ kind: 'out_of_order', rowId: row.rowId, result: null, method: options.method, keepsOpen: options.keepsOpen, seen: [] });

            return;
        }

        startMerge(row, options);
    }, [data, startMerge]);

    const requestMergeAll = useCallback((rows: PullRequestRow[], method: MergeMethod | null, trigger: Element | null, keepsOpen: boolean | null) => {
        if (data === null) {
            return;
        }

        if (!data.hasGitHubToken) {
            const first = data.pullRequests.find((row) => row.state === 'open');
            setOpenMenu(null);
            setDialog({ kind: 'no_token', rowId: first?.rowId ?? 0, result: null, method, seen: [], action: 'merge-all' });

            return;
        }

        const heads = Object.fromEntries(rows.filter((row) => row.headSha !== null).map((row) => [row.rowId, row.headSha]));
        const origin = originOf(trigger);
        setStoppedMerge(null);
        post(mergeAll.url(thread.id), { heads, ...(method === null ? {} : { method }), ...keepOpenField(keepsOpen) })
            .then((run) => track({ runId: run.id, type: 'merge-all', rowIds: Object.keys(heads).map(Number), origin, keepsOpen, isHandled: false }))
            .catch(fail('Could not start the merge'));
    }, [data, thread.id, track]);

    const assign = useCallback((row: PullRequestTarget, reviewers: string[], removed: string[]) => {
        setAssigning((previous) => previous && { ...previous, isSending: true, problem: null });
        post(requestReview.url({ thread: thread.id, row: row.rowId }), { ...(reviewers.length > 0 ? { reviewers } : {}), ...(removed.length > 0 ? { removed } : {}) })
            .then((run) => track({ runId: run.id, type: 'change', rowId: row.rowId, action: 'request-review', isHandled: false }))
            .catch((caught: unknown) => setAssigning((previous) => previous && { ...previous, isSending: false, problem: caught instanceof Error ? caught.message : 'Try again in a moment.' }));
    }, [thread.id, track]);

    const change = useCallback((row: PullRequestTarget, action: Exclude<PullRequestActionKind, 'merge'>, body: Record<string, unknown> = {}) => {
        const route = { draft, ready, 'update-branch': updateBranch, 'request-review': requestReview }[action];
        const headSha = action === 'update-branch' ? { head_sha: row.headSha } : {};
        post(route.url({ thread: thread.id, row: row.rowId }), { ...headSha, ...body })
            .then((run) => track({ runId: run.id, type: 'change', rowId: row.rowId, action, isHandled: false }))
            .catch(fail('Could not do that'));
    }, [thread.id, track]);

    // The fix runs as a turn of the thread, which takes minutes: the dialog closes so the person is not left waiting on it.
    const askToFix = useCallback((row: PullRequestTarget) => {
        setAsked((previous) => [...previous, askedKey(row)]);
        setDialog(null);
        toast.info(`Yak is fixing #${row.number}`, { description: 'Follow it in the thread. Merge again once it lands.' });
        post(fix.url({ thread: thread.id, repository: row.rowId }), {}).then(() => reload()).catch((caught: unknown) => {
            setAsked((previous) => previous.filter((key) => key !== askedKey(row)));
            fail('Could not ask Yak to fix it')(caught);
        });
    }, [thread.id, reload]);

    const arm = useCallback((row: PullRequestRow, method: MergeMethod | null, tellsOnly = false, keepsOpen: boolean | null = null) => {
        if (row.headSha === null || data === null) {
            return;
        }

        if (!data.hasGitHubToken) {
            setOpenMenu(null);
            setDialog({ kind: 'no_token', rowId: row.rowId, result: null, method, keepsOpen, seen: [], action: 'merge' });

            return;
        }

        setArming((previous) => [...previous, row.rowId]);
        armMerge(thread.id, row.rowId, row.headSha, method, tellsOnly, keepsOpen)
            .then(() => reload())
            .catch(fail('Could not arm the merge'))
            .finally(() => setArming((previous) => previous.filter((id) => id !== row.rowId)));
    }, [data, thread.id, reload]);

    const continueWithGitHub = useCallback((row: PullRequestRow | null, method: MergeMethod | null) => {
        const action = dialog?.action ?? 'merge';

        if (row?.headSha && isResumable(action)) {
            try {
                window.sessionStorage.setItem(intentKey(thread.id), JSON.stringify({ rowId: row.rowId, headSha: row.headSha, method, keepsOpen: dialog?.keepsOpen ?? null, action }));
            } catch {
                // The person connects anyway and clicks Merge again.
            }
        }

        window.location.href = data?.connectGitHubUrl ?? '/';
    }, [thread.id, data?.connectGitHubUrl, dialog?.action, dialog?.keepsOpen]);

    // The action started before the trip to GitHub continues once the token is there, and only that action: a merge with the
    // commit the person saw. GitHub can still be connecting when the person lands back, so the intent waits for the token.
    useEffect(() => {
        if (resume === null || data === null) {
            return;
        }

        const row = data.pullRequests.find((candidate) => candidate.rowId === resume.rowId && candidate.state === 'open');

        if (row === undefined) {
            clearIntent(thread.id);
            setResume(null);

            return;
        }

        if (!data.hasGitHubToken) {
            return;
        }

        clearIntent(thread.id);
        setResume(null);

        if (resume.action === 'merge') {
            post(merge.url({ thread: thread.id, row: row.rowId }), { head_sha: resume.headSha, ...(resume.method === null ? {} : { method: resume.method }), ...keepOpenField(resume.keepsOpen) })
                .then((run) => track({ runId: run.id, type: 'merge', rowId: row.rowId, origin: null, chain: [], method: resume.method, keepsOpen: resume.keepsOpen, isHandled: false }))
                .catch(fail('Could not start the merge'));
        } else {
            change(row, resume.action, resume.action === 'update-branch' ? { head_sha: resume.headSha } : {});
        }
    }, [resume, data, thread.id, track, change]);

    useEffect(() => {
        if (resume === null) {
            return undefined;
        }

        const timeout = setTimeout(() => {
            clearIntent(thread.id);
            setResume(null);
            toast.error('GitHub is not connected yet', { description: 'Try again once it finishes connecting.' });
        }, CONNECT_WAIT_MILLISECONDS);

        return () => clearTimeout(timeout);
    }, [resume, thread.id]);

    // The sheet covers most of a phone, so it goes away with the confetti; the desktop popover stays to show the result.
    const closePhoneSheet = useCallback(() => setOpenMenu((menu) => (menu === PHONE_PULL_REQUEST_MENU ? null : menu)), []);

    // A merge went through: confetti over the whole window, and when it closes the thread, the next thread opens under
    // it at once while the close runs in the background.
    const celebrate = useCallback((origin: ConfettiOrigin | null, closesThread: boolean, urls: (string | null | undefined)[]) => {
        fireMergeConfetti(origin, urls);
        closePhoneSheet();

        if (closesThread) {
            setOpenMenu(null);
            // The whole family closes with it, so the person leaves from the main thread.
            leaveEndedThread(thread.rootThreadId ?? thread.id, null);
        }
    }, [thread.id, thread.rootThreadId, closePhoneSheet]);

    // A pull request merged elsewhere (on GitHub, by a teammate) while the page is open celebrates as well.
    const seenLinks = useRef(linksKey);

    useEffect(() => {
        const now = JSON.parse(linksKey) as { url: string; state: string }[];
        const merged = newlyMerged(JSON.parse(seenLinks.current) as { url: string; state: string }[], now);
        seenLinks.current = linksKey;

        if (merged.length > 0) {
            fireMergeConfetti(null, merged);

            // A teammate's merge does not take the sheet away while the person can still act on another pull request in it.
            if (!now.some((link) => link.state === 'open' || link.state === 'draft')) {
                closePhoneSheet();
            }
        }
    }, [linksKey, closePhoneSheet]);

    // A run this browser started has ended: open what its result asks for, and celebrate a merge.
    useEffect(() => {
        if (data === null) {
            return;
        }

        const ended: Started[] = [];

        for (const entry of started) {
            if (entry.isHandled) {
                continue;
            }

            const row = entry.type === 'merge-all' ? null : data.pullRequests.find((candidate) => candidate.rowId === entry.rowId);
            const run = entry.type === 'merge' ? runOf(row ?? { actionRuns: [] }, 'merge') : entry.type === 'change' ? runOf(row ?? { actionRuns: [] }, entry.action) : data.mergeAllRun;

            if (run !== undefined && run !== null && run.id === entry.runId && run.status !== 'pending') {
                ended.push(entry);
                const failedMessage = run.message ?? 'Try again in a moment.';

                if (entry.type === 'change' && entry.action === 'request-review' && assigning?.isSending === true) {
                    const result = run.result as { outcome?: string; reason?: string | null } | null;
                    const problem = run.status === 'failed' ? failedMessage : result?.outcome === 'refused' ? (result.reason ?? 'GitHub refused it.') : null;
                    setAssigning(problem === null ? null : { ...assigning, isSending: false, problem });

                    if (result?.outcome === 'needs_token') {
                        setDialog({ kind: 'no_token', rowId: entry.rowId, result: null, method: null, seen: [], action: entry.action });
                    }
                } else if (run.status === 'failed') {
                    toast.error(entry.type === 'change' ? 'Could not do that' : 'Could not merge', { description: failedMessage });
                } else if (entry.type === 'merge') {
                    const result = run.result as MergeResult;
                    const next = entry.chain[0];
                    const nextRow = next === undefined ? undefined : data.pullRequests.find((candidate) => candidate.rowId === next);

                    if (result.outcome === 'merged' && nextRow !== undefined) {
                        startMerge(nextRow, { method: entry.method, keepsOpen: entry.keepsOpen, trigger: null, chain: entry.chain.slice(1) });
                    } else if (result.outcome === 'merged') {
                        celebrate(entry.origin, result.closesThread === true, [result.url ?? row?.url]);
                    } else {
                        const kind = dialogFor(result);

                        if (kind !== null) {
                            setOpenMenu(null);
                            setDialog({ kind, rowId: entry.rowId, result, method: result.method ?? entry.method, keepsOpen: entry.keepsOpen, seen: row === null || row === undefined ? [] : [row] });
                        }
                    }
                } else if (entry.type === 'merge-all') {
                    const result = run.result as MergeAllResult;
                    const stopped = stoppedDialog(result);

                    if (result.outcome === 'merged') {
                        celebrate(entry.origin, result.closesThread === true, result.merged.map((merged) => data.pullRequests.find((candidate) => candidate.rowId === merged.rowId)?.url));
                    } else if (stopped !== null && stopped.dialog !== null) {
                        const why: OpenDialog = { kind: stopped.dialog, rowId: stopped.rowId, result: stopped.result, method: stopped.result.method, keepsOpen: entry.keepsOpen, seen: data.pullRequests.filter((candidate) => candidate.rowId === stopped.rowId) };
                        setOpenMenu(null);
                        setDialog(why);

                        if (result.outcome === 'stopped') {
                            setStoppedMerge({ number: stopped.result.number, merged: result.merged.flatMap(({ number }) => number ?? []), reason: stoppedReason(stopped.result), dialog: why });
                        }
                    }
                } else {
                    const result = run.result as { outcome?: string; reason?: string | null } | null;

                    if (result?.outcome === 'needs_token') {
                        setOpenMenu(null);
                        setDialog({ kind: 'no_token', rowId: entry.rowId, result: null, method: null, seen: [], action: entry.action });
                    } else if (result?.outcome === 'refused') {
                        toast.error('GitHub refused it', { description: result.reason ?? undefined });
                    }
                }
            }
        }

        if (ended.length > 0) {
            setStarted((previous) => previous.map((entry) => (ended.some((done) => done.runId === entry.runId) ? { ...entry, isHandled: true } : entry)));
        }
    }, [data, started, assigning, startMerge, celebrate]);

    // The stored facts can lag behind GitHub's answer, so a blocker can show up after the dialog opened and clear later.
    useEffect(() => {
        const look = (open: OpenDialog): OpenDialog => {
            const row = data?.pullRequests.find((candidate) => candidate.rowId === open.rowId);
            const seen = row === undefined ? open.seen : withLook(open.seen, row);

            return seen === open.seen ? open : { ...open, seen };
        };

        setDialog((open) => open && look(open));
        setStoppedMerge((stopped) => {
            if (stopped === null || data === null) {
                return stopped;
            }

            const { rowId, result, seen } = stopped.dialog;

            // "Stopped at #42" goes away once #42 merged, closed or can merge again, so the bar offers the next step.
            if (result !== null && !isStillStopped(result, data.pullRequests.find((row) => row.rowId === rowId), seen)) {
                return null;
            }

            const next = look(stopped.dialog);

            return next === stopped.dialog ? stopped : { ...stopped, dialog: next };
        });
    }, [data]);

    const runningAll = started.find((entry) => entry.type === 'merge-all' && !entry.isHandled);
    const mergeAllProgress = useMemo(() => {
        if (runningAll?.type !== 'merge-all') {
            return null;
        }

        const run = data?.mergeAllRun;

        return {
            text: (run?.id === runningAll.runId ? run.message : null) ?? 'Merging',
            merged: data?.pullRequests.filter((row) => row.state === 'merged' && runningAll.rowIds.includes(row.rowId)).length ?? 0,
            total: runningAll.rowIds.length,
        };
    }, [runningAll, data]);

    const value = useMemo<PullRequestFlow>(
        () => ({
            thread,
            data,
            isLive: isEnabled,
            isLoading,
            error,
            reload,
            openMenu,
            setOpenMenu,
            dialog,
            closeDialog: () => setDialog(null),
            isMerging: (row) => runOf(row, 'merge')?.status === 'pending' || started.some((entry) => entry.type === 'merge' && entry.rowId === row.rowId && !entry.isHandled),
            isChanging: (row, action) => runOf(row, action)?.status === 'pending' || started.some((entry) => entry.type === 'change' && entry.rowId === row.rowId && entry.action === action && !entry.isHandled),
            isMergingAll: data?.mergeAllRun?.status === 'pending' || started.some((entry) => entry.type === 'merge-all' && !entry.isHandled),
            mergeAllProgress,
            stoppedMerge,
            showStoppedMerge: () => setDialog(stoppedMerge?.dialog ?? null),
            requestMerge,
            startMerge,
            requestMergeAll,
            assigning,
            openAssign: (place) => setAssigning(place === null ? null : { place, isSending: false, problem: null }),
            assign,
            change,
            askToFix,
            isAsked: (row) => asked.includes(askedKey(row)),
            continueWithGitHub,
            armMerge: arm,
            isArming: (row) => arming.includes(row.rowId),
        }),
        [thread, data, isEnabled, isLoading, error, reload, openMenu, dialog, started, mergeAllProgress, stoppedMerge, asked, arming, assigning, assign, requestMerge, startMerge, requestMergeAll, change, askToFix, continueWithGitHub, arm],
    );

    return (
        <FlowContext.Provider value={value}>
            {children}
            <MergeDialogs flow={value} />
        </FlowContext.Provider>
    );
}

