import type { Fetched } from './async';
import type { OpenPullRequest } from './existing-work';
import type { NewThreadPageData } from './threads';

/** Mirrors App\Http\Resources\WelcomeData. */
export type WelcomeData = {
    /** Whether this person can open a repository that is on Yak. */
    hasRepository: boolean;
    /** Nobody has added a repository to this Yak yet. */
    isNewInstallation: boolean;
    hasClaudeAccount: boolean;
    hasChannel: boolean;
    addRepositoryUrl: string;
    channelsUrl: string;
};

/** The viewer's open pull requests as a job last read them from GitHub; mirrors `OpenWorkList::readMine`. */
export type StartScreenPageData = { myPullRequests: Fetched<OpenPullRequest[]> };

export type WelcomePageData = NewThreadPageData & StartScreenPageData & { welcome: WelcomeData };
