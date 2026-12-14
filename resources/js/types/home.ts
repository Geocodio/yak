import type { OpenPullRequest } from './existing-work';
import type { NewThreadPageData } from './threads';

/** Mirrors App\Http\Resources\WelcomeData. */
export type WelcomeData = {
    hasRepository: boolean;
    hasClaudeAccount: boolean;
    hasChannel: boolean;
    addRepositoryUrl: string;
    channelsUrl: string;
};

/** The viewer's open pull requests as GitHub last gave them, or null when it was never asked; mirrors `OpenWorkList::rememberedMine`. */
export type StartScreenPageData = { myPullRequests: OpenPullRequest[] | null };

export type WelcomePageData = NewThreadPageData & StartScreenPageData & { welcome: WelcomeData };
