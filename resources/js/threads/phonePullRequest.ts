import { isPullRequestLive, pullRequestSummary } from '../lib/pullRequests.ts';
import { chipText, type ReviewStatus } from './reviewStatus.ts';
import type { PullRequestLink } from '@/types/redesign';

export type PullRequestWords = { text: string; tone: 'ok' | 'warn' | 'fail' | 'info' | 'accent' | 'merged' | 'muted'; isWorking?: boolean };

type Link = Pick<PullRequestLink, 'state' | 'ciStatus'>;

/** The review statuses that say nothing about what the pull request still needs, so its checks do. */
const QUIET_REVIEWS: ReviewStatus['key'][] = ['off', 'skipped', 'not_reviewed', 'merged', 'closed'];

function reviewWords(status: ReviewStatus): PullRequestWords {
    const text = chipText(status);
    // Yak works on a failed check by itself when it updates the branch with a merged fix.
    const isBroken = status.key === 'failed' || (status.key === 'reviewed' && status.tone !== 'work' && ['checks', 'conflict'].includes(status.blockers[0]?.kind));

    if (isBroken) {
        return { text, tone: 'fail' };
    }

    return status.tone === 'work' ? { text, tone: 'info', isWorking: true } : { text, tone: ({ you: 'accent', good: 'ok', idle: 'muted' } as const)[status.tone] };
}

function checksWords({ ciStatus }: Link): PullRequestWords {
    switch (ciStatus) {
        case 'pending': return { text: 'Checks running', tone: 'info', isWorking: true };
        case 'failing': return { text: 'Checks failed', tone: 'fail' };
        case 'no_answer': return { text: 'No answer from CI', tone: 'warn' };
        case 'passing': return { text: 'Checks passed', tone: 'ok' };
        default: return { text: 'Open', tone: 'ok' };
    }
}

/** What the phone's row says of one pull request: how it ended, else what its review waits for, else how its checks are doing. */
export function pullRequestWords(link: Link, { review = null, isMerging = false, isMergeable = false }: { review?: ReviewStatus | null; isMerging?: boolean; isMergeable?: boolean } = {}): PullRequestWords {
    if (link.state === 'merged') {
        return { text: 'Merged', tone: 'merged' };
    }
    if (link.state === 'closed') {
        return { text: 'Closed', tone: 'muted' };
    }
    if (isMerging) {
        return { text: 'Merging', tone: 'info', isWorking: true };
    }
    if (link.state === 'draft') {
        return { text: 'Draft', tone: 'muted' };
    }
    if (review !== null && !QUIET_REVIEWS.includes(review.key)) {
        return reviewWords(review);
    }

    return isMergeable ? { text: 'Ready to merge', tone: 'ok' } : checksWords(link);
}

/** The same for several: a review that waits for the person, the worst check of the open ones, a review at work, else how many are open and merged. */
export function pullRequestsWords(links: Link[], { isMerging = false, isMoreComing = false, review = null }: { isMerging?: boolean; /** The review that needs the person most. */ review?: ReviewStatus | null; /** Other work of the family has no pull request yet. */ isMoreComing?: boolean } = {}): PullRequestWords {
    if (links.every(({ state }) => state === 'merged')) {
        return { text: isMoreComing ? pullRequestSummary(links) : 'All merged', tone: 'merged' };
    }
    if (isMerging) {
        return { text: 'Merging', tone: 'info', isWorking: true };
    }

    if (review?.tone === 'you') {
        return reviewWords(review);
    }

    const live = links.filter(isPullRequestLive);
    const failing = live.filter(({ ciStatus }) => ciStatus === 'failing').length;

    if (failing > 0) {
        return { text: failing === live.length ? 'Checks failed' : `Checks failed on ${failing}`, tone: 'fail' };
    }

    if (review?.tone === 'work') {
        return reviewWords(review);
    }

    return live.some(({ ciStatus }) => ciStatus === 'pending') ? { text: 'Checks running', tone: 'info', isWorking: true } : { text: pullRequestSummary(links), tone: live.length > 0 ? 'ok' : 'muted' };
}
