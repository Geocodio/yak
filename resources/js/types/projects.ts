import type { Fetched } from './async';
import type { ThreadListRow } from './shell';

/** Mirrors `ProjectRefData`. `tone` picks the colour and the shape of the mark, 0 to 4. */
export type ProjectRef = { id: string; name: string; tone: number; isClosed: boolean };

/** Mirrors `SidebarProjectsData`. */
export type SidebarProject = ProjectRef & { isPinned: boolean; waitingCount: number };
export type SidebarProjects = { yours: SidebarProject[]; openCount: number };

/** Mirrors `ProjectListData`. */
export type ProjectRow = ProjectRef & { isPinned: boolean; linearNumber: string | null; linearName: string | null; openThreadCount: number; issueKeys: string[] };
export type LinearProjectRow = { id: string; name: string; url: string | null; statusType: string | null };
/** `linear` holds the projects that are only in Linear; null without a connection to Linear. */
export type ProjectList = { projects: ProjectRow[]; linear: Fetched<LinearProjectRow[]> | null };

/** Mirrors `ProjectFileData`. */
export type ProjectFileRef = { id: string; name: string; kind: string; version: number; url: string; updatedAt: string };
export type ProjectFile = ProjectFileRef & { fromTitle: string | null; isSecondVersion: boolean };

export type ProjectDecision = { id: string; text: string; at: string; byName: string | null; thread: { id: string; title: string } | null; isFromHiddenThread: boolean };

/** The question of a thread. Without `options` a person answers on the page of the thread. */
export type ProjectAsk = { kind: 'reply' | 'question'; threadId: string; id: string; text: string; options: string[] };
export type ProjectThreadRow = ThreadListRow & { ask: ProjectAsk | null };

/** Mirrors `ProjectPageData`. */
export type ProjectPage = {
    project: ProjectRef & {
        isPinned: boolean;
        linear: { number: string | null; name: string | null; url: string | null } | null;
        closed: { at: string; reason: 'person' | 'linear_completed' | 'linear_canceled' | null; byName: string | null } | null;
        reopened: { cause: string; byName: string | null; at: string; thread: { id: string; title: string } | null } | null;
        instructions: string | null;
        instructionsByName: string | null;
        instructionsChangedAt: string | null;
    };
    threads: ProjectThreadRow[];
    closedThreads: { id: string; title: string; closedAt: string | null }[];
    closedThreadCount: number;
    hiddenThreadCount: number;
    files: ProjectFile[];
    hiddenFileCount: number;
    decisions: ProjectDecision[];
    linearFailingSince: string | null;
    isLinearConnected: boolean;
    start: { repo: string; repositories: { slug: string; name: string }[]; workspace: string };
};

/** A file of the project that the thread read. */
export type UsedProjectFile = ProjectFileRef & { fromTitle: string | null; hasNewVersion: boolean; isNewVersionDelivered: boolean; readUrl: string | null; hasFailed: boolean };
/** A file that the thread gave to the project. */
export type GivenProjectFile = ProjectFileRef & { usedByTitle: string | null; usedByCount: number };

/** Mirrors `ThreadProjectData`. The parts from `position` on are there only while the thread is in a project. */
export type ThreadProject = {
    current: ProjectRef | null;
    canMove: boolean;
    question: { id: string; projectName: string; issueKey: string | null; byName: string | null } | null;
    offer: { issueKey: string; name: string } | null;
    lastMoveId: string | null;
    position?: { index: number; total: number; previousId: string | null; nextId: string | null } | null;
    uses?: UsedProjectFile[];
    gave?: GivenProjectFile[];
    otherFileCount?: number;
    decisions?: ProjectDecision[];
    /** The messages and answers of this thread that are decisions already. */
    keptSources?: string[];
    linearFailingSince?: string | null;
};
