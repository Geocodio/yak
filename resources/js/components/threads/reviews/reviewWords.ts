import type { PullRequestReview, ReviewFailure, ReviewFindingLine, ReviewGlyph, ReviewTeammate } from '@/types/reviews';

/** The dot of a finding's severity; a question is an open circle. */
export const SEVERITY_DOT: Record<ReviewFindingLine['severity'], string> = { must_fix: 'bg-fail', should_fix: 'bg-warn', consider: 'bg-faint' };

/** The words for a finding's severity. */
export function severityLabel(finding: Pick<ReviewFindingLine, 'severity' | 'isQuestion'>): string {
    return finding.isQuestion ? 'Question' : finding.severity === 'must_fix' ? 'Must fix' : finding.severity === 'should_fix' ? 'Should fix' : 'Nit';
}

export const TIER_LABEL = { careful: 'Careful', quick: 'Quick' } as const;

/** A pull request that has this many reviews or more shows one line each, so the section stays short. */
export const COLLAPSE_FROM = 3;

/** How many findings a result card shows before "N more findings". */
export const SHOWN_FINDINGS = 3;

export function clockTime(iso: string): string {
    return new Date(iso).toLocaleTimeString(undefined, { timeStyle: 'short' });
}

/** "45s", "2m", "1h 5m": how long a review has run. */
export function elapsedText(startedAt: string, now: number): string {
    const seconds = Math.max(0, Math.floor((now - Date.parse(startedAt)) / 1000));

    if (seconds < 60) {
        return `${seconds}s`;
    }

    const minutes = Math.floor(seconds / 60);

    return minutes < 60 ? `${minutes}m` : `${Math.floor(minutes / 60)}h ${minutes % 60}m`;
}

/** Whether the time the usage limit lifts has come. Without a time there is nothing to wait for. */
export function hasLimitLifted(resetsAt: string | null, now: number): boolean {
    return resetsAt === null || Date.parse(resetsAt) <= now;
}

/** The sentence for a review that stopped: the conversation line, and the reason the panel shows beside the retry. */
export function stoppedSentence(failure: ReviewFailure | null, number: number, isDeep: boolean): string {
    if (isDeep) {
        return `The deep review of #${number} didn't finish${failure?.kind === 'usage_limit' ? ': the shared Claude account hit its 5-hour limit' : ''}. The fast review stands.`;
    }

    switch (failure?.kind) {
        case 'usage_limit':
            return `Yak's review of #${number} stopped: the shared Claude account hit its 5-hour limit. Yak won't retry on its own.`;
        case 'timeout':
            return `Yak's review of #${number} failed: the run timed out.`;
        case 'sandbox':
            return `Yak's review of #${number} failed: the sandbox ran out of room.`;
        case 'output':
            return `Yak's review of #${number} failed: its answer could not be read.`;
        default:
            return `Yak's review of #${number} failed${failure?.message ? `: ${failure.message}` : '.'}`;
    }
}

/** The line a failed card shows in the panel, without the pull request. */
export function failureLine(failure: ReviewFailure): string {
    switch (failure.kind) {
        case 'timeout':
            return 'The review run timed out';
        case 'sandbox':
            return 'The sandbox ran out of room';
        case 'output':
            return 'The review answer could not be read';
        case 'usage_limit':
            return 'Shared account at its limit';
        default:
            return failure.message ?? 'The review failed';
    }
}

const TEAMMATE_TEXT: Record<ReviewTeammate['state'], string> = {
    approved: 'approved',
    changes_requested: 'changes requested',
    commented: 'commented',
    requested: 'review requested',
};

export function teammateText(teammate: ReviewTeammate): string {
    return TEAMMATE_TEXT[teammate.state];
}

export function initialsOfLogin(login: string): string {
    return login.replace(/[^a-z0-9]/gi, '').slice(0, 2).toUpperCase();
}

/** The short word a collapsed line carries for a pull request. */
export function stateWord(review: PullRequestReview): string {
    switch (review.state) {
        case 'off':
            return 'Reviews off';
        case 'skipped':
            return 'Skipped';
        case 'none':
            return 'Not reviewed';
        case 'queued':
            return 'Queued';
        case 'reviewing':
            return 'Reviewing';
        case 'deep_running':
            return 'Deep review';
        case 'deep_held':
            return 'Deep review waits';
        case 'reviewed':
            return 'Reviewed';
        case 'stale':
            return 'Out of date';
        case 'failed':
            return 'Stopped';
        case 'deep_failed':
            return 'Deep review stopped';
    }
}

export type StateTone = 'ok' | 'fail' | 'warn' | 'running' | 'muted';

export function stateTone(review: PullRequestReview): StateTone {
    switch (review.state) {
        case 'reviewing':
        case 'deep_running':
        case 'queued':
            return 'running';
        case 'failed':
            return 'fail';
        case 'deep_failed':
        case 'deep_held':
        case 'stale':
            return 'warn';
        case 'reviewed':
            return review.glyph?.tone === 'fail' ? 'fail' : review.glyph?.tone === 'warn' ? 'warn' : 'ok';
        default:
            return 'muted';
    }
}

/** The reason a pull request was left unreviewed, in the words of the panel. */
export function skipText(code: string, reason: string): string {
    switch (code) {
        case 'draft':
            return 'Skipped: draft';
        case 'fork':
            return 'Skipped: from a fork';
        case 'author_not_allowed':
            return 'Skipped: the author is not allowed to start Yak';
        case 'yak_authored_self_review_off':
            return 'Skipped: Yak-authored, self-review off';
        default:
            return `Skipped: ${reason}`;
    }
}

/** The words a screen reader gets for the chip of a pull request button or a list row. */
export function glyphLabel(glyph: ReviewGlyph): string {
    const review = glyph.tone === null ? null : glyph.mustFix === 0 ? 'Yak review: nothing to fix' : `Yak review: ${glyph.mustFix} to fix`;
    const activity = glyph.activity === 'running' ? 'Yak is reviewing' : glyph.activity === 'held' ? 'the deep review waits for the account' : glyph.activity === 'limit' ? 'the review stopped on the usage limit' : null;

    return [review, activity].filter((part): part is string => part !== null).join(', ');
}

/** Text with `code` spans cut out, so a finding can show them in the monospace font. */
export function codeParts(text: string): { text: string; isCode: boolean }[] {
    return text
        .split(/(`[^`]+`)/)
        .filter((part) => part !== '')
        .map((part) => (part.length > 2 && part.startsWith('`') && part.endsWith('`') ? { text: part.slice(1, -1), isCode: true } : { text: part, isCode: false }));
}

/** The severity order a result card uses: must-fix first, questions last. */
export function bySeverity(findings: ReviewFindingLine[]): ReviewFindingLine[] {
    const rank = (finding: ReviewFindingLine): number => (finding.isQuestion ? 3 : finding.severity === 'must_fix' ? 0 : finding.severity === 'should_fix' ? 1 : 2);

    return [...findings].sort((a, b) => rank(a) - rank(b));
}

/** The findings a result card shows at first and how many wait behind "N more findings". */
export function shownFindings(findings: ReviewFindingLine[]): { shown: ReviewFindingLine[]; more: ReviewFindingLine[] } {
    const sorted = bySeverity(findings);

    return { shown: sorted.slice(0, SHOWN_FINDINGS), more: sorted.slice(SHOWN_FINDINGS) };
}

/** Where a review event belongs among the entries of the conversation: after the last one at or before its time. -1 puts it first. */
export function placeByTime<Entry>(entries: ReadonlyArray<Entry>, timeOf: (entry: Entry) => number | null, at: string): number {
    const time = Date.parse(at);
    let index = -1;

    entries.forEach((entry, position) => {
        const entryTime = timeOf(entry);

        if (entryTime !== null && entryTime <= time) {
            index = position;
        }
    });

    return index;
}

const TONE_RANK = { fail: 3, warn: 2, ok: 1 } as const;
const ACTIVITY_RANK = { limit: 3, running: 2, held: 1 } as const;

/** One chip for several pull requests: the strongest tone, the sum of the must-fix counts, the most urgent activity. */
export function combineGlyphs(glyphs: (ReviewGlyph | null | undefined)[]): ReviewGlyph | null {
    const present = glyphs.filter((glyph): glyph is ReviewGlyph => glyph !== null && glyph !== undefined);
    const tone = present.reduce<ReviewGlyph['tone']>((strongest, glyph) => (glyph.tone !== null && (strongest === null || TONE_RANK[glyph.tone] > TONE_RANK[strongest]) ? glyph.tone : strongest), null);
    const activity = present.reduce<ReviewGlyph['activity']>((strongest, glyph) => (glyph.activity !== null && (strongest === null || ACTIVITY_RANK[glyph.activity] > ACTIVITY_RANK[strongest]) ? glyph.activity : strongest), null);

    return tone === null && activity === null ? null : { tone, mustFix: present.reduce((sum, glyph) => sum + glyph.mustFix, 0), activity };
}

function findingCount(count: number): string {
    return `${count} finding${count === 1 ? '' : 's'}`;
}

/** What a finished deep review did: the findings it added and the ones it withdrew. */
export function deepSummary(added: number, withdrawn: number): string {
    return [added > 0 ? `added ${findingCount(added)}` : 'added nothing', withdrawn > 0 ? `withdrew ${findingCount(withdrawn)}` : null].filter((part): part is string => part !== null).join(', ');
}
