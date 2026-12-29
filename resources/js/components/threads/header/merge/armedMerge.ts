import type { ArmedMerge, PullRequestRow } from '@/types/thread-pull-requests';
import { statusLines } from './statusRows.ts';

export type ArmedTone = 'info' | 'warn' | 'fail' | 'merged' | 'muted';

export type ArmedAction = { key: 'cancel' | 'address' | 'merge_anyway'; label: string };

/** Whether Yak is working on the review of the pull request: fixing, reviewing, resolving a conflict or waiting for a deep review. */
export function isYakWorking(row: Partial<Pick<PullRequestRow, 'reviewStatus'>>): boolean {
    return row.reviewStatus?.tone === 'work';
}

/**
 * The label of the arming button: while Yak works it only tells the person, otherwise the method and the word merge, so
 * it says what will happen.
 */
export function armLabel(methodLabel: string, isTelling = false): string {
    return isTelling ? 'Tell me when ready' : `${methodLabel} when ready`;
}

/**
 * Whether "Merge when ready" is the main button: something resolves by itself, either checks that still run or Yak
 * working on the review. Conflicts, a branch behind its base, requested changes, failing checks and drafts keep the
 * usual "Merge…" with its blockers.
 */
export function prefersArming(row: Pick<PullRequestRow, 'isDraft' | 'ci' | 'requiredChecks' | 'optionalFailures' | 'yakReview' | 'mergeableState' | 'hasConflicts' | 'approval' | 'merge'> & Partial<Pick<PullRequestRow, 'reviewStatus'>>): boolean {
    if (row.isDraft || row.hasConflicts || row.mergeableState === 'behind' || row.approval.changesRequestedBy.length > 0) {
        return false;
    }

    if (isYakWorking(row)) {
        return true;
    }

    if (row.merge.isMergeable) {
        return false;
    }

    return statusLines(row).find((line) => line.key === 'checks')?.tone === 'running';
}

function short(sha: string | null | undefined): string {
    return (sha ?? '').slice(0, 7);
}

function pullRequest(armed: Pick<ArmedMerge, 'number' | 'repo' | 'isOutside'>): string {
    return armed.number === null ? 'the pull request' : `${armed.isOutside === true ? armed.repo : ''}#${armed.number}`;
}

/** The look and the one-line title of an armed merge, in the menu and in the thread. */
export function armedTitle(armed: ArmedMerge): { tone: ArmedTone; title: string } {
    const number = pullRequest(armed);

    switch (armed.state) {
        case 'armed':
            return { tone: 'info', title: `${armLabel(armed.methodLabel, armed.tellsOnly)}: ${number}` };
        case 'paused':
            return { tone: 'warn', title: `Merge of ${number} paused` };
        case 'held': {
            const why: Record<string, string> = { check_failed: 'a check failed', changes_requested: 'changes requested', conflicts: 'merge conflicts', behind: 'branch is behind', draft: 'it is a draft', approval_needed: 'approval needed', blocked: 'GitHub blocks it' };

            return { tone: 'fail', title: `Holding the merge of ${number}: ${why[armed.reason ?? ''] ?? 'blocked'}` };
        }
        case 'merged':
            return { tone: 'merged', title: `Merged ${number} as ${armed.armedBy.name}` };
        case 'failed':
            return { tone: 'fail', title: `Could not merge ${number}` };
        default:
            return armed.reason === 'ready' ? { tone: 'info', title: `${number} is ready to merge` } : { tone: 'muted', title: `Merge of ${number} cancelled` };
    }
}

/** What happened, in a sentence: who armed it, what came in, what Yak needs. */
export function armedBody(armed: ArmedMerge): string {
    const detail = armed.detail ?? {};
    const who = armed.armedBy.name;

    switch (armed.state) {
        case 'armed':
            if (armed.tellsOnly) {
                return `Asked by ${who}. Yak does not merge it.`;
            }

            return (armed.waitsForPush ? `Waits for the next push, then for its checks. Merges as ${who}.` : `Armed by ${who}${armed.headSha === null ? '' : ` · commit ${short(armed.headSha)}`}. Merges as ${who} once the checks pass.`) + (armed.keepsOpen == null ? '' : armed.keepsOpen ? ' The thread stays open.' : ' The thread closes after it.');
        case 'paused':
            if (armed.reason === 'commit') {
                return `New commits came in after ${who} asked to merge (${short(detail.fromSha)} → ${short(detail.toSha)}), so Yak has not merged.`;
            }

            return `${detail.author ?? 'Someone'} ${armed.reason === 'review' ? 'reviewed' : 'commented'} after ${who} asked to merge, so Yak has not merged.`;
        case 'held':
            switch (armed.reason) {
                case 'check_failed':
                    return `${(detail.checks ?? []).join(', ') || 'A check'} failed on ${short(armed.headSha)}.${armed.isOutside === true ? '' : ' Address it before Yak merges?'}`;
                case 'changes_requested':
                    return `${(detail.by ?? []).join(', ') || 'A reviewer'} requested changes.${armed.isOutside === true ? '' : ' Address them before Yak merges?'}`;
                case 'conflicts':
                    return `The branch conflicts with its base.${armed.isOutside === true ? '' : ' Fix it before Yak merges?'}`;
                case 'behind':
                    return `The branch is behind its base.${armed.isOutside === true ? '' : ' Bring it up to date before Yak merges?'}`;
                case 'approval_needed':
                    return 'Checks passed, but the repository needs an approval first. Request a review, then merge or arm it again.';
                case 'blocked':
                    return `GitHub will not merge it yet: ${(detail.blockers ?? []).join(', ') || 'a repository rule'}. Cancel, or merge from the menu once it clears.`;
                default:
                    return 'Mark it ready for review, then arm the merge again.';
            }
        case 'merged':
            return [`Checks passed on ${short(detail.sha ?? armed.headSha)}`, armed.methodLabel.toLowerCase(), detail.branchDeleted === true ? 'branch deleted' : null].filter(Boolean).join(' · ');
        case 'failed':
            return detail.message ?? 'GitHub refused the merge.';
        default: {
            const why: Record<string, string> = {
                by_person: armed.resolvedBy === null ? 'Cancelled.' : `Cancelled by ${armed.resolvedBy}.`,
                replaced: 'A newer merge request replaced it.',
                closed: 'The pull request was closed.',
                merged_elsewhere: 'Someone merged the pull request.',
                expired: 'Nothing passed within a day, so Yak stopped waiting.',
                ready: armed.tellsOnly ? `Yak told ${who}.` : `Yak pushed review fixes after ${who} asked to merge, so it has not merged. Look at them, then merge.`,
            };

            return why[armed.reason ?? ''] ?? 'Cancelled.';
        }
    }
}

/** The buttons of an open armed merge, the main one last. The thread cannot push to a pull request outside it, so there Yak offers no fix. */
export function armedActions(armed: Pick<ArmedMerge, 'state' | 'reason'> & Partial<Pick<ArmedMerge, 'tellsOnly' | 'isOutside'>>): ArmedAction[] {
    return openActions(armed).filter(({ key }) => key !== 'address' || armed.isOutside !== true);
}

function openActions(armed: Pick<ArmedMerge, 'state' | 'reason'> & Partial<Pick<ArmedMerge, 'tellsOnly'>>): ArmedAction[] {
    switch (armed.state) {
        case 'armed':
            return [{ key: 'cancel', label: armed.tellsOnly === true ? 'Cancel' : 'Cancel merge' }];
        case 'paused':
            return [
                { key: 'cancel', label: 'Cancel' },
                { key: 'address', label: 'Ask Yak to address it' },
                { key: 'merge_anyway', label: 'Merge anyway' },
            ];
        case 'held':
            if (armed.reason === 'draft' || armed.reason === 'approval_needed' || armed.reason === 'blocked') {
                return [{ key: 'cancel', label: 'Cancel merge' }];
            }

            return [
                { key: 'cancel', label: 'Cancel merge' },
                { key: 'address', label: armed.reason === 'changes_requested' ? 'Address, then merge' : 'Fix, then merge' },
            ];
        default:
            return [];
    }
}

/** The commit "Merge anyway" arms: the new head after new commits, else the pinned one. */
export function mergeAnywayHead(armed: Pick<ArmedMerge, 'reason' | 'headSha' | 'detail'>): string | null {
    return armed.reason === 'commit' ? (armed.detail?.toSha ?? null) : armed.headSha;
}
