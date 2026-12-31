import { reviewStatusText } from '../../../../threads/reviewStatus.ts';
import type { PullRequestRow } from '@/types/thread-pull-requests';

export type StatusTone = 'ok' | 'fail' | 'muted' | 'running';

/** Whose work a row tells about, to show the yak mark or a person's picture. `login` is null for the viewer. */
export type StatusBy = 'yak' | { login: string | null };

export type StatusLine = { key: string; tone: StatusTone; label: string; note?: string; chip?: 'Optional'; by?: StatusBy };

type RowFacts = Pick<PullRequestRow, 'isDraft' | 'ci' | 'requiredChecks' | 'optionalFailures' | 'yakReview' | 'mergeableState' | 'hasConflicts' | 'approval'> & Partial<Pick<PullRequestRow, 'reviewStatus'>>;

function names(logins: string[]): string {
    return logins.length > 2 ? `${logins.slice(0, 2).join(', ')} and ${logins.length - 2} more` : logins.join(' and ');
}

function checksLine(row: RowFacts): StatusLine {
    const { requiredChecks, ci } = row;

    if (requiredChecks !== null) {
        const note = `${requiredChecks.passed} of ${requiredChecks.total} required`;

        if (requiredChecks.passed >= requiredChecks.total) {
            return { key: 'checks', tone: 'ok', label: 'CI passed', note };
        }

        return { key: 'checks', tone: ci?.status === 'failing' ? 'fail' : 'running', label: ci?.status === 'failing' ? 'Required CI failed' : 'CI is running', note };
    }

    if (ci === null) {
        return { key: 'checks', tone: 'muted', label: 'No CI' };
    }

    // A CI answer without a per-check list still says whether the CI passed.
    const note = ci.totalChecks > 0 ? `${ci.passedChecks} of ${ci.totalChecks}` : undefined;

    return ci.status === 'passing' ? { key: 'checks', tone: 'ok', label: 'CI passed', note } : ci.status === 'failing' ? { key: 'checks', tone: 'fail', label: 'CI failed', note } : { key: 'checks', tone: 'running', label: 'CI is running', note };
}

function approvalLine(row: RowFacts): StatusLine {
    const { approval } = row;
    const line = (tone: StatusTone, label: string, login: string | null = null): StatusLine => ({ key: 'approval', tone, label, by: { login } });

    if (approval.changesRequestedBy.length > 0) {
        return line('fail', `${names(approval.changesRequestedBy)} asked for changes`, approval.changesRequestedBy[0]);
    }

    if (approval.isReviewedByYou) {
        return line('ok', approval.isOwn ? 'You did your self-review' : 'You approved it');
    }

    if (approval.approvedBy.length > 0) {
        return line('ok', `${names(approval.approvedBy)} approved it`, approval.approvedBy[0]);
    }

    if (row.reviewStatus?.blockers.some(({ kind }) => kind === 'approval') === true) {
        return line('fail', 'Approval needed');
    }

    if (approval.selfReview === 'older') {
        return line('muted', 'New commits since your self-review');
    }

    if (approval.isOwn) {
        return line('muted', 'You did not look at it yet');
    }

    return approval.requestedReviewers.length > 0 && !approval.isAskedOfYou ? line('muted', `Waiting for ${names(approval.requestedReviewers)}`, approval.requestedReviewers[0]) : line('muted', 'Waits for your review');
}

const clock = (iso: string): string => new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

/** A checked pull request can still have findings that no thread works on. */
const hasOpenFindings = (status: PullRequestRow['reviewStatus']): boolean => status?.key === 'reviewed' && status.blockers.some(({ kind }) => kind === 'findings');

/** What Yak's check found or still does, in the words of every other surface. */
function reviewLine(status: PullRequestRow['reviewStatus'] | undefined): StatusLine | null {
    if (status === null || status === undefined) {
        return null;
    }

    const line = (tone: StatusTone, label: string, note?: string): StatusLine => ({ key: 'yak-review', tone, label, note, by: 'yak' });
    const { title, detail } = reviewStatusText(status, clock);

    // A rule of GitHub's has no other row, and is not Yak's work.
    if (status.key === 'reviewed' && status.blockers[0]?.kind === 'github') {
        return { key: 'yak-review', tone: 'fail', label: title, note: detail ?? undefined };
    }

    if (hasOpenFindings(status)) {
        return line('fail', 'Yak checked it: findings open', detail ?? undefined);
    }

    if (status.key === 'ready' || status.key === 'reviewed') {
        return line('ok', 'Yak checked it');
    }

    if (status.key === 'blocked' && status.counts.toFix > 0) {
        return line('fail', `Yak checked it: ${status.counts.toFix} to fix`, detail ?? undefined);
    }

    return status.tone === 'work' || status.tone === 'you' ? line(status.tone === 'work' ? 'running' : 'fail', title, detail ?? undefined) : null;
}

/** The status rows of one open pull request, in the order the menu draws them. */
export function statusLines(row: RowFacts): StatusLine[] {
    const lines: StatusLine[] = [checksLine(row), ...row.optionalFailures.map((name): StatusLine => ({ key: `optional-${name}`, tone: 'muted', label: `${name} failed`, chip: 'Optional' }))];

    if (row.isDraft) {
        return [...lines, { key: 'draft', tone: 'muted', label: 'Draft: nobody reviews it yet' }];
    }

    const review = reviewLine(row.reviewStatus);

    if (review !== null) {
        lines.push(review);
    } else if (row.yakReview.status === 'running') {
        lines.push({ key: 'yak-review', tone: 'running', label: 'Yak is checking it', by: 'yak' });
    }

    if (row.mergeableState === 'behind') {
        lines.push({ key: 'behind', tone: 'fail', label: 'Branch is behind' });
    }

    lines.push(approvalLine(row));
    lines.push(row.hasConflicts ? { key: 'conflicts', tone: 'fail', label: 'Merge conflicts' } : { key: 'conflicts', tone: 'ok', label: 'No conflicts' });

    return lines;
}

/** What a row of several pull requests says under its title. */
export function rowSummary(row: RowFacts & Pick<PullRequestRow, 'state'>): { text: string; tone: 'ok' | 'muted' | 'fail' } {
    const optional = row.optionalFailures.length > 0 ? ` · ${row.optionalFailures.length} optional failed` : '';

    if (row.isDraft) {
        return { text: `Draft · ${checksLine(row).label}`, tone: 'muted' };
    }

    if (row.hasConflicts) {
        return { text: 'Merge conflicts', tone: 'fail' };
    }

    const checks = checksLine(row);

    if (checks.tone === 'fail') {
        return { text: checks.label, tone: 'fail' };
    }

    if (row.mergeableState === 'behind') {
        return { text: 'Branch is behind', tone: 'fail' };
    }

    const approval = approvalLine(row);

    if (approval.tone === 'ok') {
        return { text: `${approval.label}${optional}`, tone: 'ok' };
    }

    if (row.approval.changesRequestedBy.length > 0) {
        return { text: `${approval.label}${optional}`, tone: 'fail' };
    }

    // CI that still runs is news that what Yak found must not replace.
    const found = checks.tone === 'running' ? null : yakFound(row.reviewStatus);

    return found === null ? { text: `${checks.label}${optional}`, tone: checks.tone === 'ok' ? 'ok' : 'muted' } : { text: `${found} · you did not review it${optional}`, tone: 'muted' };
}

/** What Yak's check says in the few words of a row in a list; null when there is no check to speak of. */
function yakFound(status: PullRequestRow['reviewStatus'] | undefined): string | null {
    if (hasOpenFindings(status ?? null)) {
        return 'Yak found problems';
    }

    switch (status?.key) {
        case 'reviewing': return 'Yak is checking it';
        case 'blocked': return status.counts.toFix > 0 ? `Yak found ${status.counts.toFix}` : null;
        case 'ready':
        case 'reviewed': return 'Yak found nothing';
        default: return null;
    }
}

/** What the button to the review page says. Before the facts of the row load, only the merge is known. */
export function reviewPageLabel(state: 'open' | 'merged' | 'closed', approval?: PullRequestRow['approval']): string {
    if (state === 'merged') {
        return 'See the review';
    }

    if (approval?.isOwn !== true) {
        return 'Open review';
    }

    return approval.selfReview === 'current' ? 'See your self-review' : 'Self-review';
}
