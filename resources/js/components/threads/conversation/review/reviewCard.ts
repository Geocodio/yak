import type { PullRequestReview, ReviewEvent } from '@/types/reviews';
import { reviewStatusText, type ReviewStatus, type ReviewStatusKey } from '../../../../threads/reviewStatus.ts';

/** stamp: Yak stamps LGTM. gate: from the stamp, Yak opens the barrier. only: nothing was missing, so Yak only opens the barrier. */
export type Clip = 'stamp' | 'gate' | 'only';

/** What the card of a pull request showed last. `eventKey` is its newest clean review, kept while the card is folded. */
export type CardMoment = { eventKey: string | null; status: ReviewStatusKey };

const CARD_STATUSES: ReviewStatusKey[] = ['reviewed', 'ready', 'merged'];

/** The review that stands in the conversation as a card: the newest one, when it found nothing and nothing came after it. */
export function cardEventOf(events: ReviewEvent[], review: Pick<PullRequestReview, 'pullRequest' | 'status'>): ReviewEvent | null {
    if (!CARD_STATUSES.includes(review.status.key)) {
        return null;
    }

    const newest = events
        .filter((event) => event.kind === 'review_posted' && event.pullRequest.url === review.pullRequest.url)
        .reduce<ReviewEvent | null>((latest, event) => (latest === null || Date.parse(event.at) >= Date.parse(latest.at) ? event : latest), null);

    return newest !== null && newest.findings.length === 0 && newest.totalFindings === 0 ? newest : null;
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

export function cardWords(status: ReviewStatus, number: number): { title: string; detail: string | null } {
    switch (status.key) {
        case 'merged': return { title: `#${number} merged`, detail: null };
        case 'ready': return { title: `#${number} is ready to merge`, detail: 'Nothing to fix' };
        // No blocker of a reviewed pull request names a time.
        default: return { title: `Yak reviewed #${number}`, detail: reviewStatusText(status, String).detail ?? 'Nothing to fix' };
    }
}
