import type { ExistingWorkThread, OpenBranch, OpenPullRequest, OpenWorkList, PickedWork } from '@/types/existing-work';

export type PullRequestLink = { repo: string; number: number };

/** Every link to a GitHub pull request in a text, in order. */
export function pullRequestLinksIn(text: string): PullRequestLink[] {
    return [...text.matchAll(/https?:\/\/(?:www\.)?github\.com\/([\w.-]+\/[\w.-]+)\/pull\/(\d{1,9})(?!\d)/gi)].map(([, repo, number]) => ({ repo, number: Number(number) }));
}

/** The first link that the new text has and the old text does not. */
export function addedPullRequestLink(before: string, after: string): PullRequestLink | null {
    const known = new Set(pullRequestLinksIn(before).map(({ repo, number }) => `${repo}#${number}`.toLowerCase()));

    return pullRequestLinksIn(after).find(({ repo, number }) => !known.has(`${repo}#${number}`.toLowerCase())) ?? null;
}

export function workOfPullRequest({ repo, branch, number, title, thread }: OpenPullRequest): PickedWork {
    return { repo, branch, pullRequest: { number, title }, thread };
}

export function workOfBranch(repo: string, { name, thread }: OpenBranch): PickedWork {
    return { repo, branch: name, pullRequest: null, thread };
}

const failedChecksText = (count: number): string | null => (count === 0 ? null : `${count} ${count === 1 ? 'check' : 'checks'} failed`);

/** "#482, feat/saved-views, by dana" in the list of one repository. */
export function pullRequestLine(pullRequest: OpenPullRequest): string {
    return [`#${pullRequest.number}`, pullRequest.isFork ? 'Yak cannot push to a fork' : pullRequest.branch, pullRequest.isMine || pullRequest.author === null ? null : `by ${pullRequest.author}`, failedChecksText(pullRequest.failedChecks)]
        .filter(Boolean)
        .join(', ');
}

/** "acme/website #482, draft, 2 checks failed" where pull requests of several repositories stand together. */
export function ownPullRequestLine(pullRequest: OpenPullRequest): string {
    return [`${pullRequest.repo} #${pullRequest.number}`, pullRequest.isDraft ? 'draft' : null, failedChecksText(pullRequest.failedChecks)].filter(Boolean).join(', ');
}

export function threadBadge(thread: ExistingWorkThread | null): string | null {
    return thread === null ? null : thread.isVisible ? 'Has a thread' : 'Private thread';
}

/** The list split into its groups, with only what matches the query. */
export function groupOpenWork(list: OpenWorkList, query: string): { mine: OpenPullRequest[]; others: OpenPullRequest[]; branches: OpenBranch[] } {
    const needle = query.trim().toLowerCase();
    const pullRequests = list.pullRequests.filter((pullRequest) => `${pullRequest.title} #${pullRequest.number} ${pullRequest.branch} ${pullRequest.author ?? ''}`.toLowerCase().includes(needle));

    return {
        mine: pullRequests.filter((pullRequest) => pullRequest.isMine),
        others: pullRequests.filter((pullRequest) => !pullRequest.isMine),
        branches: list.branches.filter((branch) => branch.name.toLowerCase().includes(needle)),
    };
}

/** What Yak does with the picked work, under the text box. */
export function workNote(work: PickedWork, isResearch: boolean): string {
    if (isResearch) {
        return `Yak reads ${work.branch} and changes nothing.`;
    }

    return work.pullRequest === null
        ? `Yak adds commits to ${work.branch} and opens a pull request for it. It never force-pushes.`
        : `Yak adds commits to ${work.branch}, fixes failed checks and answers reviews on #${work.pullRequest.number}. It never force-pushes.`;
}

/** "Start on #482", "Research this branch", "Queue on #482". */
export function startWorkLabel(work: PickedWork, isResearch: boolean, isQueueing: boolean): string {
    const target = work.pullRequest === null ? 'this branch' : `#${work.pullRequest.number}`;

    return isQueueing ? `Queue on ${target}` : isResearch ? `Research ${target}` : `Start on ${target}`;
}
