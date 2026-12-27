import { phoneApp } from './phoneApp.ts';
import type { PullRequestLink } from '@/types/redesign';

/** Open and draft pull requests still wait for a review or a merge. */
export function isPullRequestLive(pullRequest: Pick<PullRequestLink, 'state'>): boolean {
    return pullRequest.state === 'open' || pullRequest.state === 'draft';
}

const STATE_TEXT: Record<PullRequestLink['state'], string> = { open: 'Open', draft: 'Draft', merged: 'Merged', closed: 'Closed' };
const CI_TEXT: Record<PullRequestLink['ciStatus'], string | null> = { pending: 'checks running', passing: 'checks passed', failing: 'checks failed', no_answer: 'no answer from CI', none: null };

export function pullRequestStateText(pullRequest: Pick<PullRequestLink, 'state'>): string {
    return STATE_TEXT[pullRequest.state];
}

/** "Open, checks passed" for a pull request that is still live; "Merged" once it is not. */
export function pullRequestStatusText(pullRequest: Pick<PullRequestLink, 'state' | 'ciStatus'>): string {
    const ci = isPullRequestLive(pullRequest) ? CI_TEXT[pullRequest.ciStatus] : null;

    return ci === null ? STATE_TEXT[pullRequest.state] : `${STATE_TEXT[pullRequest.state]}, ${ci}`;
}

/** "3 open, 1 merged" for the screen reader name of the header button. */
export function pullRequestSummary(pullRequests: Pick<PullRequestLink, 'state'>[]): string {
    const counts = new Map<string, number>();
    for (const pullRequest of pullRequests) {
        counts.set(pullRequest.state, (counts.get(pullRequest.state) ?? 0) + 1);
    }

    return [...counts].map(([state, count]) => `${count} ${state}`).join(', ');
}

/** Only the numbers of the same repository need the repository name next to them. */
export function pullRequestLabel(pullRequest: Pick<PullRequestLink, 'repo' | 'number'>, withRepository: boolean): string {
    return withRepository ? `${pullRequest.repo}#${pullRequest.number}` : `#${pullRequest.number}`;
}

/** `noopener` makes window.open return null even when the tab opened, so the opener is cut afterwards. */
function openInNewTab(url: string): Window | null {
    const tab = window.open(url, '_blank');
    if (tab !== null) {
        tab.opener = null;
    }

    return tab;
}

/**
 * Opens every live pull request in the order given, which is the merge order. Returns how many tabs opened
 * and how many the browser refused; a pop-up blocker refuses all but the first when the click opens many.
 */
export function openPullRequests(pullRequests: Pick<PullRequestLink, 'url' | 'state'>[], open: (url: string) => unknown = openInNewTab): { opened: number; blocked: number } {
    let opened = 0;
    let blocked = 0;
    for (const pullRequest of pullRequests.filter(isPullRequestLive)) {
        // The iPhone app hands the address to another app and reads as null. iOS takes only the first of several.
        const isOpen = open(pullRequest.url) !== null || (opened === 0 && phoneApp() !== null);
        if (!isOpen) {
            blocked += 1;
        } else {
            opened += 1;
        }
    }

    return { opened, blocked };
}
