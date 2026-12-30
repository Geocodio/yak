import type { StepView } from '@/components/activity/types';
import type { ThreadDecision } from '@/types/thread-decisions';
import type { ArmedMerge } from '@/types/thread-pull-requests';
import type { StepHold } from '@/types/threads';
import type { ClaudeApiCause, ThreadEventDataMap, ChildCardData, CutReason, ChildResultData, RepositoryCardData, ApiRequestsCardData, RunSummary, WorkSummary } from '@/types/thread-events';

export type ConversationItem = {
    kind: 'text' | 'thinking' | 'tools' | 'edits' | 'result' | 'child' | 'childResult' | 'repository' | 'apiRequests' | 'agent' | 'action' | 'comment' | 'decision' | 'decisionVariants' | 'decisionOutcome' | 'stackMessage' | 'publicLimit' | 'separateThread' | 'steps' | 'armedMerge' | 'compacting' | 'compaction' | 'hold' | 'allowancesEnded' | 'autoModeOff' | 'apiRetry' | 'claudeBack';
    key: string;
    sequence: number;
    role: 'assistant';
    text?: string;
    /** Rendered markdown for `text`: the server's for a final item, the streaming render while it streams; plain `text` is shown when absent. */
    html?: string;
    /** Set when the text is a follow-up run's summary; shown as the run summary card. */
    summary?: RunSummary;
    workSummary?: WorkSummary;
    detail?: string;
    /** The tool calls of a `tools` item, drawn by the shared step rows. */
    steps?: StepView[];
    /** Wall time of a step; set only when the event payload carries it. */
    durationMs?: number;
    /** True while a tools item still has a tool use without a result. */
    running?: boolean;
    model?: string;
    /** When the entry was recorded, for the time in Claude's header. */
    at?: string;
    /** True while the block is still being written. */
    streaming?: boolean;
    /** True when an interrupt ended the block before it finished. */
    cutOff?: boolean;
    /** Who ended the block: the person (`stopped`) or a session restart (`restarted`). */
    cutReason?: CutReason;
    /** True on the words written right before a question; they never fold into the steps. */
    isQuestionNote?: boolean;
    files?: string[];
    /** How many edits an `edits` item holds; one file can be edited more than once. */
    editCount?: number;
    added?: number;
    removed?: number;
    child?: ChildCardData;
    childResult?: ChildResultData;
    /** The lines of a `stackMessage` item: one, or every brief that was sent together. On a `childResult`, the line about that report. */
    stackMessages?: ThreadEventDataMap['stack.message'][];
    repository?: RepositoryCardData;
    /** The API requests of a turn, for an `apiRequests` item. */
    apiRequests?: ApiRequestsCardData;
    /** The attributed action of an `action` item. */
    action?: ThreadEventDataMap['action'];
    /** The comment of a `comment` item. */
    comment?: ThreadEventDataMap['comment'];
    /** The decision of a `decision`, `decisionVariants` or `decisionOutcome` item. */
    decision?: ThreadDecision;
    /** The merge of an `armedMerge` item, in its latest state. */
    armedMerge?: ArmedMerge;
    /** The card of a `separateThread` item. */
    separateThread?: ThreadEventDataMap['separate_thread'];
    /** What Yak asked for in a `publicLimit` item. */
    publicLimit?: ThreadEventDataMap['public_limit'];
    /** True on the newest `publicLimit` item of the thread; only that one offers Add details. */
    isLatest?: boolean;
    /** The calls of an `edits` item, so a card can point at one. */
    toolUseIds?: string[];
    /** The tool call of an `agent` item; the agent started by it carries the same id. */
    toolUseId?: string;
    /** What a `steps` item holds, in order: the steps of one turn and the short words between them. */
    members?: ConversationItem[];
    stepCount?: number;
    durationSeconds?: number;
    /** True on the `steps` item of the turn that runs now. */
    isLive?: boolean;
    /** True while words stream right after a live `steps` item. */
    isWriting?: boolean;
    /** How a long reply the person has read is folded: to its conclusion. */
    fold?: 'conclusion';
    /** What a `compaction` item left: who started it and the tokens before and after. */
    compaction?: { trigger: 'manual' | 'auto'; preTokens: number | null; postTokens: number | null };
    /** The held step of a `hold` item. */
    hold?: StepHold;
    /** The other open steps, older first, that the answer to the open `hold` item answers too. */
    otherHolds?: StepHold[];
    /** The allowances a new session ended, for an `allowancesEnded` item. */
    allowancesEnded?: ThreadEventDataMap['allowances.ended'];
    /** Why the session runs without auto mode, for an `autoModeOff` item. */
    autoModeOff?: ThreadEventDataMap['auto_mode.off'];
    /** Claude Code's own new try of an `apiRetry` item, while Claude's API does not answer. */
    apiRetry?: { cause: ClaudeApiCause; attempt: number; maxRetries: number };
    /** Why Claude paused before a `claudeBack` item, and for how long. */
    claudeBack?: ThreadEventDataMap['claude.back'];
    /** True when the person opened a folded item. */
    isOpen?: boolean;
};
