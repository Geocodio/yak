import type { ReviewEvent, ReviewFailure, ReviewFindingLine, ReviewGlyph, ReviewTeammate } from '@/types/reviews';

/** The dot of a finding's severity; a question is an open circle. */
export const SEVERITY_DOT: Record<ReviewFindingLine['severity'], string> = { must_fix: 'bg-fail', should_fix: 'bg-warn', consider: 'bg-faint' };

/** The words for a finding's severity. */
export function severityLabel(finding: Pick<ReviewFindingLine, 'severity' | 'isQuestion'>): string {
    return finding.isQuestion ? 'Question' : finding.severity === 'must_fix' ? 'Must fix' : finding.severity === 'should_fix' ? 'Should fix' : 'Nit';
}

export function clockTime(iso: string): string {
    return new Date(iso).toLocaleTimeString(undefined, { timeStyle: 'short' });
}

/** The sentence for a check that stopped: the conversation line, and the reason the panel shows beside the retry. */
export function stoppedSentence(failure: ReviewFailure | null, number: number, isDeep: boolean): string {
    if (isDeep) {
        return `The deep check of #${number} didn't finish${failure?.kind === 'usage_limit' ? ': the shared Claude account hit its 5-hour limit' : ''}. The first check stands.`;
    }

    switch (failure?.kind) {
        case 'usage_limit':
            return `Yak's check of #${number} stopped: the shared Claude account hit its 5-hour limit. Yak won't retry on its own.`;
        case 'timeout':
            return `Yak could not finish its check of #${number}: the run timed out.`;
        case 'sandbox':
            return `Yak could not finish its check of #${number}: the sandbox ran out of room.`;
        case 'output':
            return `Yak could not finish its check of #${number}: its answer could not be read.`;
        default:
            return `Yak could not finish its check of #${number}${failure?.message ? `: ${failure.message}` : '.'}`;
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
            return 'Skipped: Yak opened it and does not check its own';
        default:
            return `Skipped: ${reason}`;
    }
}

/** The words a screen reader gets for the chip of a pull request button or a list row. */
export function glyphLabel(glyph: ReviewGlyph): string {
    const review = glyph.tone === null ? null : glyph.mustFix === 0 ? 'Yak check: nothing to fix' : `Yak check: ${glyph.mustFix} to fix`;
    const activity = glyph.activity === 'running' ? 'Yak is checking' : glyph.activity === 'held' ? 'the deep check waits for the account' : glyph.activity === 'limit' ? 'the check stopped on the usage limit' : null;

    return [review, activity].filter((part): part is string => part !== null).join(', ');
}

/** Text with `code` spans cut out, so a finding can show them in the monospace font. */
export function codeParts(text: string): { text: string; isCode: boolean }[] {
    return text
        .split(/(`[^`]+`)/)
        .filter((part) => part !== '')
        .map((part) => (part.length > 2 && part.startsWith('`') && part.endsWith('`') ? { text: part.slice(1, -1), isCode: true } : { text: part, isCode: false }));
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

/** What a follow-up or a deep review came to: "13 confirmed, nothing new" or "8 new, 1 must fix". */
export function reviewResult({ confirmed, totalFindings, mustFix, withdrawn }: Pick<ReviewEvent, 'confirmed' | 'totalFindings' | 'mustFix' | 'withdrawn'>): string {
    return [
        confirmed > 0 ? `${confirmed} confirmed` : null,
        totalFindings > 0 ? `${totalFindings} new` : 'nothing new',
        mustFix > 0 ? `${mustFix} must fix` : null,
        withdrawn > 0 ? `${withdrawn} withdrawn` : null,
    ].filter((part): part is string => part !== null).join(', ');
}
