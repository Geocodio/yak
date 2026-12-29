import type { PullRequestReview, ReviewEvent, ReviewTab } from '@/types/reviews';
import { waitingFor, type ReviewStatus, type ReviewStatusKey } from '../../../../threads/reviewStatus.ts';

const CARD_STATUSES: ReviewStatusKey[] = ['reviewed', 'ready', 'merged'];

type ReviewOfCard = Pick<PullRequestReview, 'pullRequest' | 'status'>;

/** The newest review of a pull request, when neither it nor its deep review found anything. */
function newestCleanReview(events: ReviewEvent[], review: ReviewOfCard): ReviewEvent | null {
    const newest = events
        .filter((event) => event.kind === 'review_posted' && event.pullRequest.url === review.pullRequest.url)
        .reduce<ReviewEvent | null>((latest, event) => (latest === null || Date.parse(event.at) >= Date.parse(latest.at) ? event : latest), null);

    const hasDeepFindings = newest !== null && events.some((event) => event.kind === 'deep_finished' && event.pullRequest.url === review.pullRequest.url && event.round === newest.round && event.totalFindings > 0);

    return newest !== null && !hasDeepFindings && newest.findings.length === 0 && newest.totalFindings === 0 ? newest : null;
}

/** The review that stands in the conversation as a card: the newest one, when it found nothing and nothing came after it. */
export function cardEventOf(events: ReviewEvent[], review: ReviewOfCard): ReviewEvent | null {
    return CARD_STATUSES.includes(review.status.key) && !review.status.blockers.some(({ kind }) => kind === 'findings') ? newestCleanReview(events, review) : null;
}

/**
 * The card of a pull request. `known` is the newest clean review the page knew of, also while its card is folded, and undefined for a
 * pull request the page did not know yet: a review that was there when the page opened is not new.
 */
export function cardOf(known: string | null | undefined, events: ReviewEvent[], review: ReviewOfCard): { eventKey: string | null; isNew: boolean; newest: string | null } {
    const eventKey = cardEventOf(events, review)?.key ?? null;

    return {
        eventKey,
        isNew: known !== undefined && eventKey !== null && eventKey !== known,
        newest: eventKey ?? (known === undefined ? (newestCleanReview(events, review)?.key ?? null) : known),
    };
}

export function cardTitle(key: ReviewStatusKey, number: number): string {
    switch (key) {
        case 'merged': return `#${number} merged`;
        case 'ready': return `#${number} is ready to merge`;
        default: return `Yak reviewed #${number}`;
    }
}

export type CardCheck = { word: string; state: 'done' | 'running' | 'waiting' | 'failed' };

/** The card has room for two names. */
function peopleChecks(names: string[], state: CardCheck['state']): CardCheck[] {
    return names.length > 2 ? [{ word: `${names.length} people`, state }] : names.map((word) => ({ word, state }));
}

/** What a merge needs, and how far each is. CI and an approval are left out of a pull request that has none. */
export function cardChecks({ status, tab }: { status: Pick<ReviewStatus, 'key' | 'blockers' | 'people'>; tab: Pick<ReviewTab, 'checks'> }): CardCheck[] {
    if (status.key === 'merged') {
        return [];
    }

    const isBlockedBy = (kind: ReviewStatus['blockers'][number]['kind']) => status.blockers.some((blocker) => blocker.kind === kind);
    const ci = isBlockedBy('checks') ? 'failed' : isBlockedBy('checks_running') ? 'running' : tab.checks.state === 'passed' ? 'done' : null;

    return [
        { word: 'Yak', state: 'done' },
        ...(ci === null ? [] : [{ word: 'CI', state: ci } as const]),
        ...(isBlockedBy('conflict') ? [{ word: 'Conflict', state: 'failed' } as const] : []),
        ...(isBlockedBy('draft') ? [{ word: 'Draft', state: 'waiting' } as const] : []),
        ...(isBlockedBy('behind') ? [{ word: 'Branch', state: 'waiting' } as const] : []),
        ...(isBlockedBy('github') ? [{ word: 'GitHub', state: 'waiting' } as const] : []),
        ...peopleChecks(status.people.approvedBy, 'done'),
        ...peopleChecks(waitingFor(status), 'waiting'),
        ...(isBlockedBy('approval') ? [{ word: 'Approval', state: 'waiting' } as const] : []),
    ];
}

/** How the thread around the card is divided, in percent of its length: one part per check, with a gap between them until all are done. */
export function threadParts(checks: CardCheck[]): (CardCheck & { from: number; length: number })[] {
    const gap = checks.every(({ state }) => state === 'done') ? 0 : 1;
    const length = (100 - gap * (checks.length - 1)) / checks.length;

    return checks.map((check, index) => ({ ...check, from: index * (length + gap), length }));
}
