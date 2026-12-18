import type { AddressItem, AddressRound, AddressStep, ReviewFindingLine } from '@/types/reviews';

/** The recommended option of every current step nobody answered yet, as the answers "Take all" saves. */
export function recommendedAnswers(steps: AddressStep[]): { count: number; answers: Record<string, { choices: string[]; other: string | null }> } {
    const answers: Record<string, { choices: string[]; other: string | null }> = {};

    steps.forEach((step) => {
        const recommended = step.options.find((option) => option.recommended);

        if (step.removedReason === null && step.answer === null && recommended !== undefined) {
            answers[step.id] = { choices: [recommended.label], other: null };
        }
    });

    return { count: Object.keys(answers).length, answers };
}

export const PLAN_GROUPS = [
    { key: 'fixing', title: 'Fixing now' },
    { key: 'handled', title: 'Already handled' },
    { key: 'asking', title: 'Your call' },
    { key: 'teammates', title: 'From teammates' },
] as const;

/** The plan's items by group, in the card's order; empty groups are left out. */
export function planGroups(items: AddressItem[]): { key: AddressItem['group']; title: string; items: AddressItem[] }[] {
    return PLAN_GROUPS.map((group) => ({ ...group, items: items.filter((item) => item.group === group.key) })).filter((group) => group.items.length > 0);
}

const STATUS_WORDS: Record<AddressItem['status'], string> = {
    queued: 'queued',
    fixing: 'fixing',
    fixed: 'fixed',
    held: 'held',
    handled: 'handled',
    wont_fix: "won't fix",
    skipped: 'skipped',
    asking: 'your call',
    withdrawn: 'withdrawn',
};

export function statusWord(item: Pick<AddressItem, 'status' | 'sha'>): string {
    return item.status === 'fixed' && item.sha !== null ? `fixed in ${item.sha}` : STATUS_WORDS[item.status];
}

/** The one line of a finished address round. */
export function roundLine(round: AddressRound): string {
    if (round.isQuick) {
        return [
            `Applied ${round.fixed} ${round.fixed === 1 ? 'fix' : 'fixes'} to #${round.pullRequest.number}`,
            round.skipped > 0 ? `${round.skipped} skipped` : null,
            round.sha === null ? null : `in ${round.sha}`,
            round.testsPassed === null ? null : round.testsPassed ? 'tests pass' : 'tests fail',
        ].filter((part) => part !== null).join(' · ');
    }

    return [
        `Addressed #${round.pullRequest.number}`,
        `${round.fixed} fixed`,
        round.skipped > 0 ? `${round.skipped} handled` : null,
        round.open > 0 ? `${round.open} left` : null,
        round.state === 'skipped' ? 'no new review round needed' : 'follow-up review requested',
    ].filter((part) => part !== null).join(' · ');
}

/** The findings ticked at first on a quick card: the nits. */
export function initiallyTicked(findings: ReviewFindingLine[]): number[] {
    return findings.filter((finding) => finding.severity === 'consider' && !finding.isQuestion).map((finding) => finding.id);
}

/** The review state of one of the viewer's pull requests on the start screen, or null before any review. */
export function reviewStateOf(review: { isReviewed: boolean; openFindings: number; mustFix: number } | undefined): { label: string; tone: 'fail' | 'warn' | 'ok' } | null {
    if (review === undefined || !review.isReviewed) {
        return null;
    }

    if (review.mustFix > 0) {
        return { label: `${review.mustFix} must fix`, tone: 'fail' };
    }

    return review.openFindings > 0 ? { label: `${review.openFindings} open ${review.openFindings === 1 ? 'finding' : 'findings'}`, tone: 'warn' } : { label: 'Reviewed, nothing open', tone: 'ok' };
}
