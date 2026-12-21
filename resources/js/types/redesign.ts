/** Mirrors the array shapes in `App\Http\Resources\Redesign\*`. */

import type { AutomationProposal, AutomationSchedule } from './automations';

export type Step = { title: string; state: 'pending' | 'active' | 'done' };

export type BoardRowState =
    | 'planned'
    | 'starting'
    | 'waiting'
    | 'working'
    | 'needs_you'
    | 'checks'
    | 'ready'
    | 'merged'
    | 'closed'
    | 'failed'
    | 'stopped'
    | 'done';

export type PullRequestLink = {
    number: number;
    url: string;
    state: 'open' | 'draft' | 'merged' | 'closed';
    /** `none` when the repository has no checks, `no_answer` when its checks never answered. */
    ciStatus: 'pending' | 'passing' | 'failing' | 'no_answer' | 'none';
    repo: string;
    additions: number | null;
    deletions: number | null;
    changedFiles: number | null;
};

export type BoardMessage = { id: number; direction: 'sent' | 'received'; kind: string; text: string; at: string };

export type BoardSpan = { kind: 'waiting' | 'working' | 'checks' | 'recording'; from: string; to: string | null };

/** Text for a public repo that waits until a person sends it. */
export type PublicTextCheck = { id: string; kind: 'brief' | 'message' | 'rerun' | 'answer'; text: string; repo: string; reason: string | null; revision: number };

export type BoardRow = {
    key: string;
    threadId: string | null;
    position: number | null;
    name: string;
    title: string;
    repo: string | null;
    model: string | null;
    modelLabel: string | null;
    effort: string | null;
    brief: string;
    why: string | null;
    state: BoardRowState;
    stateText: string;
    steps: Step[];
    pullRequest: PullRequestLink | null;
    resultSummary: string | null;
    messages: BoardMessage[];
    spans: BoardSpan[];
    question: { id: string; text: string } | null;
    /** Who works with the sub-thread directly since somebody took it over, as a sentence. */
    takenOver: string | null;
    repoIsPublic: boolean;
    /** The text of this sub-thread that waits for a person, oldest first. */
    publicTextChecks: PublicTextCheck[];
    /** A person sent text that has not reached the sub-thread yet. */
    publicTextIsSentAndWaits: boolean;
    /** Who decides, when the viewer cannot; null when the viewer can or nothing waits. */
    publicTextDecider: string | null;
    createdAt: string | null;
    startedAt: string | null;
    finishedAt: string | null;
    seconds: number | null;
    actions: { canRerun: boolean; canEdit: boolean; canLeaveOut: boolean; canStop: boolean; canOverride: boolean };
};

export type ThreadBoard = {
    headline: string | null;
    isPlan: boolean;
    isWaitingForStart: boolean;
    canStart: boolean;
    readyCount: number;
    totalCount: number;
    anchorSequence: number | null;
    rows: BoardRow[];
    jointTest: { state: 'waiting' | 'running' | 'passed' | 'failed'; summary: string | null } | null;
};

export type ChecklistItem = {
    position: number;
    text: string;
    target: 'preview' | 'files' | 'pull_request' | 'walkthrough' | 'question';
    repo: string | null;
    /** The thread whose panel shows what to check: a sub-thread, or the thread itself. */
    threadId: string;
    href: string | null;
    isDone: boolean;
    doneBy: string | null;
};

export type OpenQuestion = {
    id: string;
    kind: 'reply' | 'sub_thread';
    threadId: string;
    from: string | null;
    /** The first name of the person it asks; null when it asks the viewer, or nobody in particular. */
    forName: string | null;
    questions: { text: string; options: string[] }[];
    canAnswer: boolean;
};

export type WaitingForPlace = {
    place: number;
    total: number;
    since: string;
    running: { title: string | null; seconds: number }[];
    canRunNext: boolean;
    isNext: boolean;
};

/** `replyUntil` is set while a reply opens the merged thread again, so the message box stays. */
export type ClosedInfo = { reason: string; closedAt: string; canReopen: boolean; openPullRequests: number; replyUntil: string | null };

export type ConnectionRequest = {
    id: number;
    kind: 'sign_in' | 'sensitive' | 'github_link';
    connection: string;
    /** What Yak wants to do on GitHub, for a `github_link` card. */
    reason: string | null;
    personName: string | null;
    isForViewer: boolean;
    canAllow: boolean;
    canDecline: boolean;
    /** Who must do what, for a viewer who cannot allow it. */
    whoCanAllow: string | null;
    othersCount: number;
    signInUrl: string | null;
};

/** Without more than its name for a viewer who may not read what it does: a private automation of somebody else. */
export type AutomationCard = { id: string; name: string; isActive: true; url: string } | {
    id: string;
    /** Goes back with "Turn on", which is refused when the draft changed since. */
    revision: string;
    name: string;
    trigger: 'time' | 'call' | 'check' | 'event';
    /** Null for a time: the browser writes it. */
    triggerText: string | null;
    schedule: AutomationSchedule | null;
    timezone: string | null;
    what: string;
    isDraft: boolean;
    isPrivate: boolean;
    hasTeamAccount: boolean;
    /** People besides the viewer who are told when it is for the team. */
    tellsOthers: string[];
    isActive: boolean;
    canTurnOn: boolean;
    /** Connection tools that change something, as `slug.tool`; the person may allow them when turning on. */
    writeTools: { name: string; label: string; connection: string; isAllowed: boolean }[];
    url: string;
    /** What the setup run wrote with its reasons, null for a draft from before they existed. */
    proposal: AutomationProposal | null;
    repositories: string[];
};
