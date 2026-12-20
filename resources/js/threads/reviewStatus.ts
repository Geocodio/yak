export type ReviewStatusKey = 'merged' | 'closed' | 'off' | 'skipped' | 'reviewing' | 'resolving' | 'fixing' | 'checking' | 'deep_waiting' | 'paused' | 'failed' | 'needs_you' | 'reply' | 'blocked' | 'unreviewed_commits' | 'not_reviewed' | 'ready' | 'reviewed';

/** Where the review of one pull request stands. Mirrors `ReviewStatusData`, which decides it; this file only words it. */
export type ReviewStatus = {
    key: ReviewStatusKey;
    /** idle: not reviewed. work: Yak works. you: a person's turn. good: reviewed. */
    tone: 'idle' | 'work' | 'you' | 'good';
    counts: { done: number; total: number; questions: number; stuck: number; replies: number; toFix: number; newCommits: number; round: number };
    at: string | null;
    reason: string | null;
    blockers: { kind: 'checks' | 'conflict' | 'teammate' | 'approval' | 'checks_running'; name: string | null }[];
    hasOpenQuestion: boolean;
};

const plural = (count: number, one: string, many = `${one}s`): string => `${count} ${count === 1 ? one : many}`;

function title({ key, counts }: ReviewStatus): string {
    switch (key) {
        case 'merged': return 'Merged';
        case 'closed': return 'Closed';
        case 'reviewing': return counts.newCommits > 0 ? 'Reviewing the new commits' : 'Reviewing';
        case 'resolving': return 'Fixing a merge conflict';
        case 'fixing': return `Fixing ${Math.min(counts.done + 1, counts.total)} of ${counts.total}`;
        case 'checking': return 'Checking the fixes';
        case 'deep_waiting': return 'Deep review waits';
        case 'paused': return 'Paused at the usage limit';
        case 'failed': return 'Review failed';
        case 'needs_you':
            if (counts.questions > 0 && counts.stuck > 0) {
                return `${counts.questions + counts.stuck} need you`;
            }

            return counts.questions > 0 ? `${plural(counts.questions, 'question')} for you` : plural(counts.stuck, 'fix needs you', 'fixes need you');
        case 'reply': return `${plural(counts.replies, 'reply', 'replies')} for you`;
        case 'blocked': return `${counts.toFix} to fix`;
        case 'unreviewed_commits': return 'New commits not reviewed';
        case 'ready': return 'Ready to merge';
        case 'reviewed': return 'Reviewed';
        default: return 'Not reviewed';
    }
}

const BLOCKERS = { checks: 'Checks failed', conflict: 'Merge conflict', approval: 'Approval missing', checks_running: 'Waiting for CI' };

/** Whether another thread works on the pull request, so nothing about it can be answered here. `ReviewStatusData` gives this reason. */
export function isElsewhere(status: ReviewStatus): boolean {
    return status.reason === 'In another thread';
}

function detail(status: ReviewStatus, time: (iso: string) => string): string | null {
    const { key, counts, at, reason, blockers } = status;
    const question = isElsewhere(status) ? reason : status.hasOpenQuestion && key !== 'needs_you' ? `${plural(counts.questions, 'question')} for you` : null;

    switch (key) {
        case 'fixing':
        case 'checking':
        case 'reviewing': return question ?? (counts.round > 0 ? `Round ${counts.round}` : null);
        case 'deep_waiting': return at === null ? question : `Starts at ${time(at)}`;
        case 'paused': {
            if (reason !== null) {
                return reason;
            }

            const done = counts.total > 0 ? `${counts.done} of ${counts.total} fixed` : null;

            return at === null ? done : done === null ? `Resets at ${time(at)}` : `${done} · resets at ${time(at)}`;
        }
        case 'needs_you':
            if (counts.stuck > 0) {
                return counts.questions === 0 && counts.round > 1 ? `Failed in ${counts.round} rounds` : reason;
            }

            return counts.total > 0 && counts.done === counts.total ? 'Everything else is fixed and checked' : reason;
        case 'ready': return counts.total > 0 && counts.round > 0 ? `${plural(counts.total, 'item')} settled in ${plural(counts.round, 'round')}` : null;
        case 'unreviewed_commits': return at === null ? null : `Next review at ${time(at)}`;
        case 'reviewed': {
            const first = blockers[0];

            return first === undefined ? null : first.kind === 'teammate' ? `Waiting for ${first.name}` : BLOCKERS[first.kind];
        }
        default: return reason;
    }
}

/** The words of a review status, the same on the header, the bar above the message box and the Review tab. */
export function reviewStatusText(status: ReviewStatus, time: (iso: string) => string): { title: string; detail: string | null } {
    return { title: title(status), detail: detail(status, time) };
}
