import type { SentryPolicyValues } from '@/types/automations';
import type { ModelFamily, PickerAccount, Routing } from '@/types/claudeAccounts';

export type RepositorySummary = {
    slug: string;
    name: string;
    /** What the viewer may do in it on GitHub. */
    access: 'admin' | 'write' | 'read';
    ciLabel: string;
    setupStatus: string;
    sandboxBaseVersion: number | null;
    currentBaseVersion: number;
    isActive: boolean;
    isDefault: boolean;
    isPublic: boolean;
    isVisibilityUnknown: boolean;
    tasksTotal: number;
    tasks7d: number;
    prReviewEnabled: boolean;
    prReviews30d: number;
    /** Its dataset waits for an admin. False for people who are no admin of Yak. */
    needsDatasetApproval: boolean;
    approvalLevel: number;
    approvalMode: 'off' | 'shadow' | 'enforce';
};

export type RepositoryDetail = {
    slug: string;
    name: string;
    description: string | null;
    agentInstructions: string | null;
    gitUrl: string | null;
    path: string;
    defaultBranch: string;
    publicSiteUrl: string | null;
    isActive: boolean;
    isDefault: boolean;
    defaultResponsibleUserId: number | null;
    ciSystem: string;
    sentryProjects: string[];
    /** The repository's own Sentry policy: a field is null when it follows the default. */
    sentryPolicy: { [K in keyof SentryPolicyValues]: SentryPolicyValues[K] | null };
    prReviewEnabled: boolean;
    deploymentsEnabled: boolean;
    previewRepairEnabled: boolean;
    pathExcludes: string[] | null;
    githubFullName: string;
    githubUrl: string | null;
    githubNameDiverged: boolean;
};

export type SentryProjectOption = { value: string; label: string; linkedTo: string | null };

export type RepositoryOptions = {
    ciSystems: { value: string; label: string }[];
    users: { value: string; label: string }[];
    defaultPathExcludes: string[];
};

export type ManifestData = {
    port: number;
    healthProbePath: string;
    coldStart: string;
    checkoutRefresh: string;
    wakeTimeoutSeconds: number;
};

export type SandboxData = {
    snapshot: string | null;
    baseVersion: number | null;
    latestBaseVersion: number;
};

export type SetupHistoryRow = {
    status: string;
    id: string;
    url: string;
    startedAgo: string;
    duration: string;
};

export type RepositoryStats = {
    tasks: number;
    tasks7d: number;
    reviews30d: number;
};

export type RepositoryDocsLinks = {
    guide: string;
    config: string;
    adding: string;
    setup: string;
    claudeMd: string;
    routing: string;
    prReview: string;
    refresh: string;
    rerunSetup: string;
    previews: string;
};

export type GitHubSearchRepo = {
    id: number | null;
    fullName: string;
    name: string;
    description: string | null;
    defaultBranch: string;
    cloneUrl: string;
    private: boolean;
    language: string | null;
    pushedAt: string | null;
};

export type YakConfigFile = {
    name: string;
    valid: boolean;
    error: string | null;
    validCommitSha: string | null;
    errorCommitSha: string | null;
    errorCommitUrl: string | null;
    errorPullRequest: { number: number; title: string; url: string } | null;
    blobUrl: string | null;
    editUrl: string | null;
};

export type YakConfig = {
    state: 'read' | 'unreachable' | 'unavailable';
    setupStatus: string;
    setupRunUrl: string | null;
    commitSha: string | null;
    commitUrl: string | null;
    readAt: string | null;
    readError: string | null;
    directoryUrl: string | null;
    configPullRequest: { number: number; title: string; url: string } | null;
    files: YakConfigFile[];
    values: {
        description: string | null;
        agentInstructions: string | null;
        publicSiteUrl: string | null;
        ciSystem: string | null;
        prReviewEnabled: boolean | null;
        pathExcludes: string[] | null;
        reviewPolicy: Record<string, unknown> | null;
        reviewApproval: Record<string, unknown> | null;
        previewManifest: Record<string, unknown> | null;
        previewScript: boolean;
        hasConcernsFile: boolean;
    };
};

/** Mirrors the array shape returned by app/Services/CoOwner/CoOwnerGateStatus.php. */
export type CoOwnerGateStatus = {
    mode: string;
    source: 'file' | 'none';
    profile: { path: string; concernCount: number } | null;
    fallbackOwner: { name: string; resolves: boolean } | null;
};

/** Mirrors the array shape returned by App\Http\Resources\RepositoryClaudeAccountData. */
export type RepositoryClaudeAccounts = {
    accounts: PickerAccount[];
    mySetting: { accountId: number | null; model: string | null; effort: string | null };
    /** The routes of this repository alone. */
    routing: Routing;
    globalSystemAccountId: number | null;
    models: ModelFamily[];
    docsUrl: string;
};

/** A repository the GitHub App can see that is not on Yak yet. Mirrors InstallationRepositories::addable(). */
export type AddableRepository = GitHubSearchRepo & { archived: boolean };

/** Why the person sees the repositories they see. Mirrors App\Http\Resources\RepositoryAccessData. */
export type RepositoryAccess = {
    state: 'not_connected' | 'reading' | 'unreachable' | 'late' | 'ready';
    login: string | null;
    readAt: string | null;
    canConnect: boolean;
};

/** A GitHub account whose repositories the add page lists. Mirrors `GitHubAccount` in InstallationRepositories. */
export type GitHubAccount = {
    login: string;
    isPersonal: boolean;
    /** `none`: the person gave the app no repository of theirs yet. `private`: the app may work only in the company's account. */
    state: 'connected' | 'none' | 'private';
    /** Where the person chooses on GitHub which repositories Yak may use. */
    url: string | null;
};

/** The `catalog` prop of the add page: a background read, `loading` until the first answer lands. */
export type AddableCatalog = {
    state: 'loading' | 'ready' | 'refreshing' | 'unreachable';
    repositories: AddableRepository[];
    error: string | null;
    onYakCount: number;
    /** Yak cannot ask GitHub in this person's name until they connect their account, for the first time or again. */
    connect: 'connect' | 'reconnect' | null;
    accounts: GitHubAccount[];
};

/** One row of the setup progress page. Mirrors RepositorySetupProgressData::rows(). */
export type SetupProgressRow = {
    slug: string;
    name: string;
    state: 'ready' | 'running' | 'waiting' | 'failed';
    position: number | null;
    detail: string;
    prReviewEnabled: boolean;
    repositoryUrl: string;
    setupUrl: string | null;
};
