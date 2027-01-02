import type { Fetched } from './async';
import type { OpenPullRequest } from './existing-work';
import type { LinearTicketsData } from './linear';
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
    /** The day the first person signed up, as YYYY-MM-DD. */
    installedOn: string | null;
};

export type StartScreenPageData = {
    /** The viewer's open pull requests as a job last read them from GitHub; mirrors `OpenWorkList::readMine`. */
    myPullRequests: Fetched<OpenPullRequest[]>;
    /** Null while Linear is not connected and the viewer cannot connect it. */
    linearTickets: LinearTicketsData | null;
};

export type WelcomePageData = NewThreadPageData & StartScreenPageData & { welcome: WelcomeData };
