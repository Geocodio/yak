import { reviewStatusText } from '../../../../threads/reviewStatus.ts';
import type { PullRequestRow } from '@/types/thread-pull-requests';

export type StatusTone = 'ok' | 'fail' | 'muted' | 'running';

export type StatusLine = { key: string; tone: StatusTone; label: string; note?: string; chip?: 'Optional'; action?: 'mark_reviewed' };

type RowFacts = Pick<PullRequestRow, 'isDraft' | 'ci' | 'requiredChecks' | 'optionalFailures' | 'yakReview' | 'mergeableState' | 'hasConflicts' | 'approval'> & Partial<Pick<PullRequestRow, 'reviewStatus'>>;

function names(logins: string[]): string {
    return logins.length > 2 ? `${logins.slice(0, 2).join(', ')} and ${logins.length - 2} more` : logins.join(' and ');
}

function checksLine(row: RowFacts): StatusLine {
    const { requiredChecks, ci } = row;

    if (requiredChecks !== null) {
        const note = `${requiredChecks.passed} of ${requiredChecks.total} required`;

        if (requiredChecks.passed >= requiredChecks.total) {
            return { key: 'checks', tone: 'ok', label: 'Checks passed', note };
        }

        return { key: 'checks', tone: ci?.status === 'failing' ? 'fail' : 'running', label: ci?.status === 'failing' ? 'Required checks failing' : 'Checks running', note };
    }

    if (ci === null) {
        return { key: 'checks', tone: 'muted', label: 'No checks' };
    }

    // A CI answer without a per-check list still says whether the checks passed.
    const note = ci.totalChecks > 0 ? `${ci.passedChecks} of ${ci.totalChecks}` : undefined;

    return ci.status === 'passing' ? { key: 'checks', tone: 'ok', label: 'Checks passed', note } : ci.status === 'failing' ? { key: 'checks', tone: 'fail', label: 'Checks failed', note } : { key: 'checks', tone: 'running', label: 'Checks running', note };
}

function approvalLine(row: RowFacts): StatusLine {
    const { approval } = row;
    const isNeeded = row.reviewStatus?.blockers.some(({ kind }) => kind === 'approval') === true;
    const missing = { key: 'approval', tone: isNeeded ? 'fail' : 'muted', label: isNeeded ? 'Approval needed' : 'Not reviewed yet' } as const;

    if (approval.changesRequestedBy.length > 0) {
        return { key: 'approval', tone: 'fail', label: `Changes requested by ${names(approval.changesRequestedBy)}` };
    }

    if (approval.isReviewedByYou) {
        return { key: 'approval', tone: 'ok', label: 'Approved by you' };
    }

    if (approval.approvedBy.length > 0) {
        return { key: 'approval', tone: 'ok', label: `Approved by ${names(approval.approvedBy)}` };
    }

    if (approval.canMarkReviewed) {
        return { ...missing, action: 'mark_reviewed' };
    }

    return approval.requestedReviewers.length > 0 ? { key: 'approval', tone: 'muted', label: `Waiting for ${names(approval.requestedReviewers)}` } : missing;
}

const clock = (iso: string): string => new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

/** What Yak's review still needs, in the words of every other surface: Yak at work, or a person's turn. */
function reviewLine(status: PullRequestRow['reviewStatus'] | undefined): StatusLine | null {
    // The other rows say what is missing after the review, except for a rule of GitHub's that has no row.
    if (status === null || status === undefined || (status.key === 'reviewed' && status.blockers[0]?.kind !== 'github') || (status.tone !== 'work' && status.tone !== 'you')) {
        return null;
    }

    const { title, detail } = reviewStatusText(status, clock);

    return { key: 'yak-review', tone: status.tone === 'work' ? 'running' : 'fail', label: title, note: detail ?? undefined };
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
        lines.push({ key: 'yak-review', tone: 'running', label: 'Yak is reviewing' });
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
        return { text: `Draft · ${checksLine(row).label.toLowerCase()}`, tone: 'muted' };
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

    return approval.tone === 'ok' ? { text: `${approval.label.replace('Approved by you', 'You approved')}${optional}`, tone: 'ok' } : { text: `${checks.label}${optional}`, tone: checks.tone === 'ok' ? 'ok' : 'muted' };
}
