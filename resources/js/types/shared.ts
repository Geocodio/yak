import type { RepositoryAccess } from './repositories';
import type { ActionRun } from './async';
import type { ChangelogPopoutData } from './changelog';
import type { ModelFamily } from './claudeAccounts';
import type { LookView } from './look';
import type { NewThreadPageData } from './threads';
import type { OperationsPanelData, ThreadListData } from './shell';

export type SetupProps = {
    hasOwnAccount: boolean;
    brokenAccount: { id: number; name: string } | null;
    hasDevice: boolean;
    latestDeviceName: string | null;
    needsYakAccount: boolean;
    hasLinkedGitHub: boolean;
    opensPullRequestsAsYou: boolean;
    installCommand: string;
    loginCommand: string;
    manualInstallCommands: string[];
    models: ModelFamily[];
    appName: string;
};

export type SharedProps = {
    auth: { user: { id: number; name: string; email: string; initials: string; isAdmin: boolean } | null };
    flash: { success?: string | null; error?: string | null; link?: { label: string; href: string } | null; id?: string | null; /** Takes back what `success` says. */ undo?: string; startedRunId?: number; /** The secret address of a call automation that was just turned on. */ callUrl?: string; claudeAccountRunKind?: string | null; connectedAccount?: { name: string; kind: string; defaultModel: string | null; defaultEffort: string | null; expiresAt: string | null } | null };
    /** The signed-in person's recent settings actions by kind; absent while there are none. */
    userActionRuns?: Record<string, ActionRun> | null;
    /** Set while the phone's web view shows the page: the shell around the content is left out. */
    embed: { bridge: number } | null;
    /** True when the page was opened in the Mac or iPhone app, which cannot add devices, keys or accounts. */
    isDesktopSession?: boolean;
    /** Present, and true, only on a full page load in a browser of a person with the Mac app. */
    hasMacApp?: true;
    nav: { activeTaskCount: number; needsYouCount: number; attentionCount?: number; hasLinearTickets?: true } | null;
    threadList: ThreadListData | null;
    /** How many pull requests wait for the person's review; 0 in the phone's web view. */
    reviewCount?: number;
    /** How many things wait for the person in their own automations; absent while there are none. */
    automationCount?: number;
    /** Present only while the person's look is not the default. */
    look?: LookView;
    newThread?: Omit<NewThreadPageData, 'emailToYakAddress'> & { /** Whether the start screen has Linear tickets to start from. */ hasLinear?: boolean };
    operationsPanel: OperationsPanelData | null;
    setup: SetupProps | null;
    /** Null for a guest and inside the phone's web view. */
    repositoryAccess: RepositoryAccess | null;
    /** Null when an admin hides it and on an install without a built image. */
    version: { commit: string; url: string; deployedAt: string | null } | null;
    /** Present, and true, only for a signed-in person outside an embed. */
    hasAsk?: true;
    /** Present, and true, only when the newest changelog entry is newer than this person's last visit. */
    changelogUnread?: true;
    /** Present only while there is a feature this person has not seen, and has not dismissed. */
    changelogPopout?: ChangelogPopoutData;
    /** Present, and true, only while the day came that this person let an idea rest until. */
    hasAwakeIdea?: true;
    /** Present while a Yak update holds new work back; null otherwise. */
    yakUpdate: { startedAt: string } | null;
    docs: { baseUrl: string };
    emailToYakAddress: string | null;
    attachmentLimits: { maxFiles: number; maxFileBytes: number };
};

export type PageProps<T = Record<string, unknown>> = SharedProps & T;
