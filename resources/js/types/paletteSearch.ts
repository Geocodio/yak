import type { ThreadLineRow } from '../components/shell/threadLine';

/** Mirrors the array shape documented on App\Http\Resources\PaletteSearchData. */
export type PaletteSearchThread = {
    id: string;
    title: string;
    repo: string;
    branch: string | null;
    status: 'open' | 'closed';
    previewUrl: string | null;
    pullRequestUrl: string | null;
    lastActivityAt: string | null;
    /** Where the thread stands for the viewer, as its sidebar row says it. Absent from an older server. */
    listRow?: ThreadLineRow;
};

export type PaletteSearchRepository = {
    slug: string;
    name: string;
    url: string;
    githubUrl: string | null;
    /** The new-thread dialog lists only active repositories. */
    isActive: boolean;
};

export type PaletteSearchPullRequest = {
    number: number;
    title: string;
    repo: string;
    url: string;
    threadId: string | null;
    reviewUrl: string | null;
};

/** An open pull request on GitHub with the searched number that no thread in Yak has. */
export type PaletteGitHubPullRequest = {
    number: number;
    title: string;
    repo: string;
    url: string;
    isDraft: boolean;
};

/** A page of Yak's docs, at the section that matches best. Mirrors App\Services\DocsSearch::search(). */
export type PaletteSearchDoc = {
    title: string;
    /** Empty for the text at the top of the page. */
    heading: string;
    url: string;
    snippet: { text: string; isMatch: boolean }[];
};

export type PaletteSearchResults = {
    threads: PaletteSearchThread[];
    repositories: PaletteSearchRepository[];
    pullRequests: PaletteSearchPullRequest[];
    /** Only for a query that is a pull request number; GitHub is read in a queued job, so the first answer is `loading`. */
    gitHubPullRequests?: { state: 'loading' | 'ready' | 'refreshing' | 'unreachable'; pullRequests: PaletteGitHubPullRequest[] } | null;
    docs?: PaletteSearchDoc[];
};
