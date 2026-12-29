import type { ComponentType, ReactNode } from 'react';
import type { FilesMode, FocusRequest } from '@/threads/panels/files/filesMode';
import type { ReviewFocus, ReviewTarget } from '@/threads/panels/review/reviewFocus';
import type { ShownVariants, ThreadDecision } from '@/types/thread-decisions';
import type { CoOwnerData } from '@/types/coOwner';
import type { PersonRef } from '@/types/people';
import type { ThreadBoard } from '@/types/redesign';
import type { ThreadReviews } from '@/types/reviews';
import type { StackData } from '@/types/stack';
import type { SharedFile, TeleportData, ThreadAppNotes, ThreadCapacity, ThreadComposer, ThreadData, ThreadMilestone, ThreadNotice, ThreadRequest, ThreadRunDetails, ThreadResearchReport, ThreadRunSummary, ThreadWalkthrough } from '@/types/threads';
import type { ThreadDiffSummary } from '@/types/thread-changes';
import type { ThreadNotesHandle } from '@/threads/notes/useThreadNotes';

export type PanelProps = {
    thread: ThreadData;
    /** The id of the open dock panel; a sub-thread beside its parent reads which one from it. */
    activeDockId?: string | null;
    canDrive: boolean;
    notice?: ThreadNotice | null;
    /** The files Claude made for the person, newest last. */
    sharedFiles?: SharedFile[];
    /** Every decision of the thread, as the conversation's event feed last carried it. */
    decisions?: ThreadDecision[];
    /** Which variants of a decision the person looks at now; null while none show. */
    shownVariants?: ShownVariants | null;
    onShownVariantsChange?: (shown: ShownVariants | null) => void;
    /** Opens both variants of a decision over the whole window. */
    onCompareVariants?: (decision: ThreadDecision) => void;
    /** The decision whose variants fill the window now, so Preview does not show them a second time. */
    comparedDecisionId?: number | null;
    /** The latest walkthrough recording; null when the thread has none. */
    walkthrough?: ThreadWalkthrough | null;
    /** The newest research report; null when the thread has none. */
    researchReport?: ThreadResearchReport | null;
    /** The review state of each pull request of the thread and its sub-threads; undefined shows the Reviews group's skeleton. */
    reviews?: ThreadReviews;
    /** How many archived walkthrough versions sit earlier in the conversation. */
    earlierWalkthroughCount?: number;
    /** Where the request came from and how far it got; undefined shows the group's skeleton. */
    request?: ThreadRequest;
    /** The plan board of a main thread; null while it has no plan. */
    board?: ThreadBoard | null;
    /** The latest co-owner request of the thread, pending or decided; null when none was made. */
    coOwner?: CoOwnerData | null;
    /** What the runs took; undefined shows the group's skeleton. */
    runDetails?: ThreadRunDetails;
    /** The runs of the thread; whether any is active says if the thread is still running. */
    runs?: ThreadRunSummary[];
    /** What each run reached, in time order; the Links group reads the latest CI result from it. */
    milestones?: ThreadMilestone[];
    composerState?: ThreadComposer['state'];
    capacity?: ThreadCapacity | null;
    composer?: ThreadComposer;
    /** Catalog label of each model id and family alias. */
    modelLabels?: Record<string, string>;
    accountName?: string | null;
    environmentSwitch?: TeleportData['environmentSwitches'][number] | null;
    /** The thread's stack, loaded once by the page; null until it arrives. */
    stack?: StackData | null;
    reloadStack?: () => void;
    /** The thread's stored diff, loaded once by the page; null until it arrives. */
    diff?: ThreadDiffSummary | null;
    /** True until the page's first diff load settles. */
    isDiffLoading?: boolean;
    /** Opens Files in Changed mode, on one file when a path is given. */
    onOpenChanges?: (path?: string) => void;
    /** Opens another view, such as Preview. */
    onSelectView?: (id: string) => void;
    /** Closes the dock so the conversation shows. */
    onShowConversation?: () => void;
    /** Opens Files in Everything mode, with one file in the editor. */
    onOpenFile?: (path: string) => void;
    /** The Files mode asked for; null lets the view pick by whether the thread has changes. */
    filesMode?: FilesMode | null;
    onFilesModeChange?: (mode: FilesMode) => void;
    onAddSubThread?: () => void;
    onTeleport?: () => void;
    /** Closes the Overview rail when it floats over a view. */
    onCloseRail?: () => void;
    /** The file the Files view was asked to show. */
    focusRequest?: FocusRequest | null;
    /** The thread whose changed files the Files view was asked to show; null for the page's own thread. A new `id` asks again. */
    changesOf?: { threadId: string | null; id: number } | null;
    /** A review link's request to show the commits pushed since Yak's review in Files; a new `id` asks again. */
    reviewFocus?: ReviewFocus | null;
    /** A request to open the Review tab on a pull request and one thing in it; a new `id` asks again. */
    reviewTarget?: ReviewTarget | null;
    /** The thread's notes and what a person can do with them; undefined where notes are not wanted. */
    notes?: ThreadNotesHandle;
    /** Opens the place a note was left and its pin there, by the note's number. */
    onShowNotePin?: (number: number) => void;
    /** Asks Preview to show a target, and a note's pin on it; a new `id` asks again. */
    previewRequest?: { target: string; noteNumber: number | null; id: number; /** The version of a file to open; the latest without it. */ version?: number; path?: string | null; app?: string | null; apiRequestId?: string; apiResponseId?: string; apiCompareWithId?: string } | null;
    /** How many `api_requests.changed` events arrived; the Requests view reads its list again when it changes. */
    apiRequestsVersion?: number;
    /** Puts a message into the composer for the person to read and send; nothing is sent. */
    onAskYak?: (message: string) => void;
    /** Opens a shared HTML file in Preview, on a note's pin when given. */
    onOpenSharedFile?: (fileId: string, noteNumber?: number) => void;
    /** The Changed / Everything switch, placed at the top of the file tree. */
    modeSwitch?: ReactNode;
    /** The teammate this person follows; the view shows who and takes their scroll. Null when nobody is followed. */
    follow?: { person: PersonRef; scrollY: number | null; onStop: () => void } | null;
    /** What notes on the running app need; absent while the install setting is off, which keeps the Preview tab as it was. */
    appNotes?: ThreadAppNotes | null;
    /** The person moved to another output by hand, which ends following. `target` says which one when they picked it from the list, and `isPinned` that they chose one version of it. */
    onPersonNavigate?: (target?: string, isPinned?: boolean) => void;
    /** The thread is an idea with a screen of its own: Preview is its picture, over the row of everything made so far. */
    isIdea?: boolean;
};

/** How many files changed; the page knows it before the diff itself is loaded. */
export type ChangeCount = Pick<ThreadDiffSummary, 'filesCount'>;

/** What the page knows beyond the thread that a dock panel's visibility may read. */
export type DockPage = { hasReviews: boolean };

export type Panel = {
    id: string;
    label: string;
    /** Ascending; ties keep registration order. */
    order: number;
    component: ComponentType<PanelProps>;
    /** Hides the panel for threads it does not apply to. `page` says what the page knows beyond the thread. */
    visible: (thread: ThreadData, page: DockPage) => boolean;
    /** A component that renders its own count (or nothing) beside the label. */
    badge?: ComponentType<{ thread: ThreadData; diff?: ChangeCount | null }>;
};

/** One group of the Overview rail. It renders its own heading and hides itself when it has nothing to show. */
export type OverviewSection = {
    id: string;
    /** Ascending; ties keep registration order. */
    order: number;
    component: ComponentType<PanelProps>;
    visible: (thread: ThreadData) => boolean;
};

const overviewSections = new Map<string, OverviewSection>();
const dockPanels = new Map<string, Panel>();

/** Adds a group to the thread page's Overview rail. Registering an id twice replaces it. */
export function registerOverviewSection(section: OverviewSection): void {
    overviewSections.set(section.id, section);
}

/** Adds a view to the thread page's header (preview, files, terminal). */
export function registerDockPanel(panel: Panel): void {
    dockPanels.set(panel.id, panel);
}

function visibleEntries<T extends { order: number; visible: (thread: ThreadData, page: DockPage) => boolean }>(registry: Map<string, T>, thread: ThreadData, page: DockPage = { hasReviews: false }): T[] {
    return [...registry.values()].filter((entry) => entry.visible(thread, page)).sort((a, b) => a.order - b.order);
}

export function overviewSectionsFor(thread: ThreadData): OverviewSection[] {
    return visibleEntries(overviewSections, thread);
}

export function dockPanelsFor(thread: ThreadData, page: DockPage = { hasReviews: false }): Panel[] {
    return thread.hasRepository ? visibleEntries(dockPanels, thread, page) : [];
}
