import type { MergeAllResult, MergeBlocker, MergeMethod, MergeResult, PullRequestRow, ThreadPullRequestsData } from '@/types/thread-pull-requests';

export type MergeDialog = 'head_moved' | 'blocked' | 'bypass' | 'refused' | 'no_token' | null;

/** Which dialog a finished merge run opens. A merge that went through opens none: the menu shows it and the confetti fires. */
export function dialogFor(result: Pick<MergeResult, 'outcome' | 'canBypass'>): MergeDialog {
    switch (result.outcome) {
        case 'head_moved':
            return 'head_moved';
        case 'blocked':
            return result.canBypass ? 'bypass' : 'blocked';
        case 'refused':
            return 'refused';
        case 'needs_token':
            return 'no_token';
        default:
            return null;
    }
}

/** The pull request that stopped a merge all run, and the dialog its result opens. */
export function stoppedDialog(result: MergeAllResult): { rowId: number; result: MergeResult; dialog: MergeDialog } | null {
    if (result.stoppedAt === null) {
        return null;
    }

    return { rowId: result.stoppedAt.rowId, result: result.stoppedAt.result, dialog: dialogFor(result.stoppedAt.result) };
}

/** Why a merge of several stopped, in one sentence for the bar. */
export function stoppedReason(result: Pick<MergeResult, 'outcome' | 'blockers' | 'reason'>): string {
    const why = result.outcome === 'head_moved' ? 'It has new commits' : (result.blockers[0]?.label ?? result.reason ?? 'GitHub did not merge it');

    return `${why.replace(/\.$/, '')}.`;
}

/** The method a merge starts with: the person's usual one when the repository allows it, else the first allowed. */
export function defaultMethod(row: Pick<PullRequestRow, 'merge'>): MergeMethod | null {
    const methods = row.merge.methods ?? [];
    const allowed = methods.filter((method) => method.isAllowed);

    return allowed.find((method) => method.method === row.merge.defaultMethod)?.method ?? allowed[0]?.method ?? null;
}

export function methodLabel(row: Pick<PullRequestRow, 'merge'>, method: MergeMethod | null): string {
    return row.merge.methods?.find((candidate) => candidate.method === method)?.label ?? 'Merge';
}

type AfterMergeFacts = { pullRequests: Pick<PullRequestRow, 'rowId' | 'state'>[]; afterMerge: ThreadPullRequestsData['afterMerge'] };

/** The other pull requests that hold the thread open once these are merged, in words; null when none does. */
export function othersOpen(data: AfterMergeFacts, mergingRowIds: number[]): string | null {
    const count = data.pullRequests.filter((row) => row.state === 'open' && !mergingRowIds.includes(row.rowId)).length + data.afterMerge.otherOpenPullRequests;

    return count === 0 ? null : count === 1 ? 'a pull request is still open' : `${count} pull requests are still open`;
}

/** Why the thread stays open whatever the person chooses, once these pull requests are merged; null when they can choose. */
export function holdReason(data: AfterMergeFacts, mergingRowIds: number[]): string | null {
    const because = data.afterMerge.staysOpenBecause;

    return othersOpen(data, mergingRowIds) ?? (because === null ? null : because.charAt(0).toLowerCase() + because.slice(1).replace(/\.$/, ''));
}

export type MergeChoice = { label: string; keepsOpen: boolean };

export type MergeLabels = { usual: string; /** Keeps the thread open for the next message. */ keep: string; /** Keeps it open, and Yak starts what is still to do. */ continue: string; close: string };

/**
 * The two ways to merge, the highlighted one first: go on with what Claude says is still to do, else the usual merge,
 * which closes the thread.
 */
export function mergeChoices(remainingWork: string | null, labels: MergeLabels): [MergeChoice, MergeChoice] {
    return remainingWork === null
        ? [{ label: labels.usual, keepsOpen: false }, { label: labels.keep, keepsOpen: true }]
        : [{ label: labels.continue, keepsOpen: true }, { label: labels.close, keepsOpen: false }];
}

type Facts = Pick<PullRequestRow, 'headSha' | 'hasConflicts' | 'mergeableState' | 'isDraft' | 'requiredChecks' | 'ci' | 'approval' | 'merge'>;

/** Whether the facts of the pull request no longer show this blocker. */
function looksCleared(blocker: MergeBlocker, row: Facts, earlier: Facts): boolean {
    switch (blocker.kind) {
        case 'failing_check':
            return row.requiredChecks !== null ? row.requiredChecks.passed >= row.requiredChecks.total : row.ci?.status === 'passing';
        case 'conflicts':
            return !row.hasConflicts && row.mergeableState !== 'unknown';
        case 'behind':
            return row.mergeableState !== 'behind' && row.mergeableState !== 'unknown';
        case 'draft':
            return !row.isDraft;
        case 'other':
            // GitHub named no fact for it (still computing, a rule it does not list): new facts since an earlier look are the signal to try again.
            return row.headSha !== earlier.headSha || row.mergeableState !== earlier.mergeableState;
        case 'missing_approval':
            return row.approval.approvedBy.length > earlier.approval.approvedBy.length;
        default:
            return false;
    }
}

/**
 * How a blocker stands now. GitHub named it when the merge was tried, so a fact that already looked fine then (Yak's copy
 * of it lags) does not clear it: only a change since one of the looks in `seen`, the facts from the stop until now, or a
 * pull request that became mergeable since one of them.
 */
export function isCleared(blocker: MergeBlocker, row: Facts, seen: Facts[]): boolean {
    return seen.some((earlier) => (row.merge.isMergeable && !earlier.merge.isMergeable) || (looksCleared(blocker, row, earlier) && (blocker.kind === 'missing_approval' || blocker.kind === 'other' || !looksCleared(blocker, earlier, earlier))));
}

/** What the meter and the footer button read. */
export function blockerProgress(blockers: MergeBlocker[], row: Facts, seen: Facts[]): { cleared: boolean[]; clearedCount: number; total: number; isAllCleared: boolean } {
    const cleared = blockers.map((blocker) => isCleared(blocker, row, seen));
    const clearedCount = cleared.filter(Boolean).length;

    return { cleared, clearedCount, total: blockers.length, isAllCleared: clearedCount === blockers.length };
}

/** The looks at a pull request since its merge stopped, with this one added when it shows something new. */
export function withLook<T extends Facts>(seen: T[], row: T): T[] {
    return JSON.stringify(seen.at(-1)) === JSON.stringify(row) ? seen : [...seen, row];
}

const UNNAMED: MergeBlocker = { kind: 'other', label: '', detail: '', fix: null };

/**
 * Whether the pull request that stopped a merge of several still holds it: it is open, and what stopped it is not cleared.
 * New commits stop it only until the page shows them.
 */
export function isStillStopped(result: Pick<MergeResult, 'outcome' | 'headSha' | 'blockers'>, row: (Facts & Pick<PullRequestRow, 'state'>) | undefined, seen: Facts[]): boolean {
    if (row === undefined || row.state !== 'open' || (result.outcome === 'head_moved' && result.headSha !== null && row.headSha === result.headSha)) {
        return false;
    }

    return !blockerProgress(result.blockers.length === 0 ? [UNNAMED] : result.blockers, row, seen).isAllCleared;
}

/** The open pull requests that this one builds on, in merge order. One that merges by itself has none. */
export function earlierOpen<T extends Pick<PullRequestRow, 'rowId' | 'state' | 'mergeAll'>>(rows: T[], rowId: number): T[] {
    const after = rows.find((row) => row.rowId === rowId)?.mergeAll?.mergesAfter ?? [];

    return rows.filter((row) => row.state === 'open' && after.includes(row.rowId));
}

type MergeRow = Pick<PullRequestRow, 'number' | 'state' | 'isDraft' | 'hasConflicts' | 'mergeableState' | 'merge' | 'ci' | 'mergeAll' | 'reviewStatus'>;

/** Why a pull request does not merge yet, in a few words. */
export function stayReason(row: MergeRow): string {
    if (row.isDraft) {
        return 'it is a draft';
    }
    if (row.hasConflicts) {
        return 'it has conflicts';
    }
    if (row.mergeableState === 'behind') {
        return 'it is behind its base';
    }
    if (row.ci?.status === 'failing') {
        return 'its checks failed';
    }

    const review = row.reviewStatus;

    if (review?.blockers.some(({ kind }) => kind === 'teammate' || kind === 'approval')) {
        return 'it needs a review';
    }
    if (review?.blockers.some(({ kind }) => kind === 'checks_running')) {
        return 'its checks are running';
    }
    if (review != null && !['ready', 'reviewed', 'off', 'skipped'].includes(review.key)) {
        return "Yak's review is not done";
    }

    return 'it is not ready';
}

/**
 * The pull requests "Merge #a and #b" merges: every one the server says is ready and waits for no other. The rest stay,
 * and the caption says why.
 */
export function mergeAllPlan<T extends MergeRow>(rows: T[], methodLabelText: string | null): { toMerge: T[]; button: string; caption: string } | null {
    const open = rows.filter((row) => row.state === 'open');
    const toMerge = open.filter((row) => row.mergeAll?.isIncluded);

    if (toMerge.length < 2) {
        return null;
    }

    const stays = open.filter((row) => !row.mergeAll?.isIncluded);
    const names = toMerge.map((row) => `#${row.number}`);
    const button = stays.length === 0 && toMerge.length > 2 ? `Merge all ${toMerge.length}` : `Merge ${names.slice(0, -1).join(', ')} and ${names.at(-1)}`;
    const staysText = stays.map((row) => (row.mergeAll?.waitsFor == null ? `#${row.number} stays: ${stayReason(row)}.` : `#${row.number} waits for ${row.mergeAll.waitsFor}.`)).join(' ');

    return { toMerge, button, caption: `In order, ${methodLabelText === null ? "each repo's default method" : shortMethod(methodLabelText).toLowerCase()}.${staysText === '' ? '' : ` ${staysText}`}` };
}

/** "Squash and merge" reads as "squash" in a caption. */
export function shortMethod(label: string): string {
    return label.replace(/ and merge$/i, '').replace(/^Create a /i, '');
}

/** How many problems the Merge button warns about before the merge is tried. */
export function blockerCount(row: MergeRow & { requiredChecks: { passed: number; total: number } | null }): number {
    return [row.requiredChecks !== null && row.requiredChecks.passed < row.requiredChecks.total && row.ci?.status === 'failing', row.hasConflicts, row.mergeableState === 'behind'].filter(Boolean).length;
}

const INTENT_PREFIX = 'yak.merge-intent.';

/** What the person started before the trip to GitHub: only that action resumes. A merge of several and a review request (it needs reviewers) are not kept. */
export type IntentAction = 'merge' | 'draft' | 'ready' | 'update-branch';

export type MergeIntent = { rowId: number; headSha: string; method: MergeMethod | null; keepsOpen: boolean | null; action: IntentAction };

export function isResumable(action: string): action is IntentAction {
    return action === 'merge' || action === 'draft' || action === 'ready' || action === 'update-branch';
}

/** The merge a person started before they went to GitHub to connect: kept per thread, resumed when they come back. */
export function intentKey(threadId: string): string {
    return `${INTENT_PREFIX}${threadId}`;
}

export function parseIntent(raw: string | null): MergeIntent | null {
    if (raw === null) {
        return null;
    }

    try {
        const value = JSON.parse(raw) as Partial<MergeIntent>;

        return typeof value.rowId === 'number' && typeof value.headSha === 'string' ? { rowId: value.rowId, headSha: value.headSha, method: value.method ?? null, keepsOpen: value.keepsOpen ?? null, action: value.action !== undefined && isResumable(value.action) ? value.action : 'merge' } : null;
    } catch {
        return null;
    }
}

/** The methods every one of these pull requests' repositories allows: what a merge of all of them can use. */
export function commonMethods(rows: Pick<PullRequestRow, 'merge'>[]): { method: MergeMethod; label: string; isAllowed: boolean }[] {
    const first = rows[0]?.merge.methods ?? [];

    return first.map((entry) => ({ ...entry, isAllowed: rows.every((row) => row.merge.methods?.find((candidate) => candidate.method === entry.method)?.isAllowed === true) }));
}

/** The method a merge of several starts with: the first row's usual one if all allow it, else the first all allow. */
export function defaultCommonMethod(rows: Pick<PullRequestRow, 'merge'>[]): MergeMethod | null {
    const allowed = commonMethods(rows).filter((method) => method.isAllowed);

    return allowed.find((method) => method.method === rows[0]?.merge.defaultMethod)?.method ?? allowed[0]?.method ?? null;
}

/** The pull requests that turned merged since the page last saw them; one the page never saw open is left out. */
export function newlyMerged(before: { url: string; state: string }[], now: { url: string; state: string }[]): string[] {
    return now.filter((link) => link.state === 'merged' && before.some((earlier) => earlier.url === link.url && earlier.state !== 'merged')).map((link) => link.url);
}
