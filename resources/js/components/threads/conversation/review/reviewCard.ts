import type { PullRequestReview, ReviewEvent, ReviewTab } from '@/types/reviews';
import { waitingFor, type ReviewStatus, type ReviewStatusKey } from '../../../../threads/reviewStatus.ts';

/** stamp: Yak stamps LGTM. gate: from the stamp, Yak opens the barrier. only: nothing was missing, so Yak only opens the barrier. */
export type Clip = 'stamp' | 'gate' | 'only';

/** What the card of a pull request showed last. `eventKey` is its newest clean review, kept while the card is folded. */
export type CardMoment = { eventKey: string | null; status: ReviewStatusKey };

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

/** What a page knows when it opens: a review that is already there was stamped before, also while its card is folded. */
export function firstMoment(events: ReviewEvent[], review: ReviewOfCard): CardMoment {
    return { eventKey: newestCleanReview(events, review)?.key ?? null, status: review.status.key };
}

export function nextMoment(before: CardMoment | null, event: ReviewEvent | null, status: ReviewStatusKey): CardMoment {
    return { eventKey: event?.key ?? before?.eventKey ?? null, status };
}

/** The clip a change plays. The first moment a page knows is no change. */
export function clipFor(before: CardMoment | null, now: CardMoment, hasCard: boolean): Clip | null {
    if (before === null || !hasCard) {
        return null;
    }

    const isSameReview = before.eventKey === now.eventKey;

    if (now.status === 'reviewed') {
        return isSameReview ? null : 'stamp';
    }

    if (now.status === 'ready') {
        return !isSameReview ? 'only' : before.status === 'ready' ? null : 'gate';
    }

    return null;
}

/** Only WebKit shows the transparency of the MP4, and it shows none for the WebM. Every WebKit browser and web view sends this version; Chrome sends 537.36. */
export function needsMp4(userAgent: string): boolean {
    return /AppleWebKit\/605\./.test(userAgent);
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
