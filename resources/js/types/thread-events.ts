import type { StepImage } from '@/components/activity/types';
import type { ThreadAgent } from '@/types/thread-agents';
import type { PersonRef } from '@/types/people';
import type { ThreadDecision } from '@/types/thread-decisions';
import type { ArmedMerge } from '@/types/thread-pull-requests';

export type CutReason = 'stopped' | 'restarted';

/** Mirrors `App\Enums\ThreadStatus`. */
export type ThreadStatus = 'open' | 'closed';

/** Mirrors `App\Enums\TurnState`. */
export type TurnState =
    | 'pending'
    | 'waiting_for_account'
    | 'waiting_for_sandbox'
    | 'running'
    | 'completed'
    | 'failed'
    | 'stopped_by_guard'
    | 'interrupted';

/** A follow-up run's summary split for the run summary card; mirrors ThreadEventProjector::summary(). */
export type RunSummary = {
    /** Each change as rendered Markdown. */
    changes: string[];
    /** Text around the change list, rendered. */
    introHtml: string;
    replies: { commentId: number; html: string }[];
    descriptionHtml: string | null;
};

/** The closing summary of work that has no pull request yet; mirrors ThreadEventProjector::summary(). */
export type WorkSummary = {
    summaryHtml: string;
    /** Each point of "What to check", rendered. */
    checks: string[];
    /** The other sections with their headings, rendered. */
    restHtml: string;
};

export type AssistantBlock =
    | { type: 'text'; text: string; html?: string; summary?: RunSummary; workSummary?: WorkSummary }
    | { type: 'thinking'; text: string }
    | { type: 'tool_use'; id: string; name: string; input: Record<string, unknown> };

/** Why Claude's API did not answer; mirrors `App\Services\ClaudeAccounts\ClaudeApiError`. */
export type ClaudeApiCause = 'overloaded' | 'rate_limited' | 'server_error' | 'unreachable' | 'yak_connection';

export type TranscriptEntry = (
    | { role: 'assistant'; messageId: string; blocks: AssistantBlock[]; blockIndex?: number; startedAt?: string; cutOff?: boolean; cutReason?: CutReason }
    | { role: 'tool_result'; toolUseId: string; isError: boolean; text: string; truncated?: boolean; images?: StepImage[] }
    | { role: 'system'; subtype: 'init'; model?: string; sessionId?: string }
    | { role: 'system'; subtype: 'compacting' }
    | { role: 'system'; subtype: 'api_retry'; cause: ClaudeApiCause; attempt: number; maxRetries: number }
    | { role: 'system'; subtype: 'compact_boundary'; trigger: 'manual' | 'auto'; preTokens: number | null; postTokens: number | null; durationMs: number | null }
    | { role: 'user'; uuid?: string; text: string; kind: 'prompt' | 'steer' }
    | {
          role: 'result';
          subtype: string;
          isError: boolean;
          /** Null when `cause` or a card of the thread says what went wrong. */
          text: string | null;
          /** Set when Claude's API did not answer. The turn may go on after a wait. */
          cause?: ClaudeApiCause;
          html?: string;
          summary?: RunSummary;
          workSummary?: WorkSummary;
          costUsd: number;
          durationMs: number;
          numTurns: number;
      }
) & {
    /** Set on a line an agent wrote; Claude's own transcript leaves these out and the agent's log shows them. */
    agentId?: string;
};

/** One entry an agent wrote, with its place and time in the thread's feed. */
export type AgentEntry = { sequence: number; at: string; entry: TranscriptEntry };

export type ChildCardState = 'starting' | 'queued' | 'working' | 'waiting' | 'done' | 'failed' | 'closed';

/** The latest state of one sub-thread, as the parent's conversation shows it. */
export type ChildCardData = {
    childThreadId: string;
    name: string;
    kind: string;
    model: string | null;
    state: ChildCardState;
    step: string | null;
    /** Changes with the to-do list of the sub-thread. An event of an earlier release has none. */
    stepsKey?: string | null;
    resultSummary: string | null;
    branch: string | null;
    messagesPaused: boolean;
    mergedAt: string | null;
    question: string | null;
    filesChanged: number | null;
    additions: number | null;
    deletions: number | null;
    conflictResolved: boolean;
    decision: string | null;
};

/** A sub-thread's result or failure, delivered to this thread at the point it appears in the conversation. */
export type ChildResultData = {
    id: number;
    childThreadId: string;
    title: string;
    kind: string;
    state: 'done' | 'failed';
    reason: string | null;
    html: string;
    text: string;
    /** When the event was recorded; set by the reducer from the envelope. */
    at: string;
};

export type RepositoryCardState = 'running' | 'setup' | 'done' | 'setup_failed' | 'no_access' | 'connected';

/** What the GitHub app can see of a repository Yak cannot use yet. */
export type RepositoryGitHubFacts = {
    description: string | null;
    isPrivate: boolean;
    language: string | null;
    defaultBranch: string | null;
    pushedAt: string | null;
};

/** The latest state of one repository Claude added, as the conversation shows it. */
export type RepositoryCardData = {
    /** The thread repository row, or null when the clone was denied before one existed. */
    id: number | null;
    repo: string;
    role: 'changes' | 'context';
    state: RepositoryCardState;
    path: string | null;
    reason: string | null;
    cloneSeconds: number | null;
    setupSeconds: number | null;
    output: string | null;
    error: string | null;
    /** `no_access` only. `not_in_yak`: the GitHub app can see it, Yak has no active repository for it. `inactive`: Yak has it but it is switched off. `app_missing`: the GitHub app cannot see it. */
    cause?: 'not_in_yak' | 'inactive' | 'app_missing' | null;
    /** `no_access` only. Null when the GitHub app cannot see the repository. */
    github?: RepositoryGitHubFacts | null;
    /** `no_access` only. The stored slug of a switched-off repository, where an admin turns it back on. */
    repositorySlug?: string | null;
    /** `no_access` only. Everyone who can connect it, or the admins a member asked once somebody did. */
    admins?: { id: number; name: string }[];
    /** `no_access` only. Where an owner of the GitHub organization installs the app, when the cause is `app_missing`. */
    installUrl?: string | null;
    /** `no_access` only. The member who asked the admins, and when. */
    askedBy?: { id: number; name: string } | null;
    askedAt?: string | null;
    /** `no_access` only. A member asked, and no admin has a device that can get the notification. */
    noAdminNotified?: boolean;
    /** `connected` only. */
    connectedAt?: string | null;
};

/** One request Claude sent and kept, as the card in the conversation lists it. Every word comes from Yak's rows; only `name` is Claude's. */
export type ApiRequestsCardLine = {
    requestId: string;
    responseId: string;
    name: string;
    /** The preview app that receives the request. */
    app: string;
    method: string;
    path: string;
    expectedStatus: number | null;
    /** Null when the request did not get an answer. */
    status: number | null;
    state: 'answered' | 'failed' | 'canceled';
    /** Against the last send that had another code fingerprint in the turn; null says nothing. */
    comparison: 'same' | 'changed' | null;
    earlierResponseId: string | null;
    /** The values Claude asked to see, read from the stored response; a null value means the path is not in it. */
    shows: { path: string; value: string | null; isUnknown: boolean }[];
    codeFingerprint: string | null;
};

/** The requests Claude kept in one turn, with the thread's newest code fingerprint at the time the card was drawn. */
export type ApiRequestsCardData = {
    turnId: number | null;
    lines: ApiRequestsCardLine[];
    fingerprint: string | null;
    /** True when a line was sent before the last code change. */
    isStale: boolean;
    /** Set when the card is drawn again after a code change: the page keeps it where it was. */
    isRedraw?: boolean;
};

export type ThreadEventType = 'entry' | 'delta' | 'block.cut' | 'stream.reset' | 'turn' | 'thread' | 'message.state' | 'diff.updated' | 'child' | 'child.result' | 'stack.message' | 'repository' | 'question' | 'agent.started' | 'agent.progress' | 'agent.finished' | 'action' | 'comment' | 'notes.changed' | 'api_requests.changed' | 'api_requests.card' | 'decision' | 'public_limit' | 'separate_thread' | 'setup' | 'armed_merge' | 'hold' | 'allowances.ended' | 'allowances.removed' | 'auto_mode.off' | 'claude.back';

/** One brief, message, question, answer, result or failure between this thread and a sub-thread. */
export type StackMessageData = {
    threadId: string;
    /** The sub-thread's name as a slug, such as `mobile`. */
    name: string;
    direction: 'sent' | 'received';
    kind: 'brief' | 'message' | 'question' | 'answer' | 'result' | 'failure';
    /** At most 300 characters. */
    text: string;
    at: string;
    /** How long the sub-thread worked, on a result or a failure. */
    seconds: number | null;
};

export type SeparateThreadData = {
    key: string;
    /** `starting` while the named files are copied. */
    state: 'starting' | 'started';
    /** How many files went along. */
    files: number;
    /** The files that did not come along, each with its reason, such as `sample.zip (over 25 MB)`. */
    missing: string[];
    /** Null when this person may not open the new thread. */
    thread: { id: string; title: string; repo: string | null; visibility: string; isWaitingForRepository: boolean } | null;
};

export type ThreadEventDataMap = {
    entry: TranscriptEntry;
    delta: { blockKey: string; kind: 'text' | 'thinking'; text: string; offset: number; startedAt?: string };
    'block.cut': { blockKey: string; cutReason?: CutReason };
    'stream.reset': Record<string, never>;
    turn: { turnId: number; state: TurnState };
    thread: { status: ThreadStatus; sandboxState: string; runnerState: string; blockedReason: string | null; pullRequestOpening?: 'opening' | 'failed' | null; ownerSide?: 'yak' | 'device'; showKey?: string };
    'message.state': { uuid: string; state: 'sent' | 'queued' | 'started' | 'completed' | 'cancelled' };
    'diff.updated': Record<string, never>;
    /** A note was added, changed, sent, answered or moved; live only, with no data. */
    'notes.changed': Record<string, never>;
    'api_requests.changed': Record<string, never>;
    /** The kept API requests of one turn; the page keeps the latest per turn. */
    'api_requests.card': ApiRequestsCardData;
    child: ChildCardData;
    'child.result': Omit<ChildResultData, 'at'>;
    /** A brief, message, question, answer, result or failure between the main thread and a sub-thread; stored on the main thread. */
    'stack.message': StackMessageData;
    repository: RepositoryCardData;
    question: { open: boolean };
    /** A held step opened or was answered; the page reloads its held steps. */
    hold: { open: boolean };
    /** A new Claude session ended the allowances of these ids; absent from an older event. */
    'allowances.ended': { count: number; ids?: string[] };
    /** A person took an allowance back; the page reloads the list. */
    'allowances.removed': { id: string };
    /** The session runs without auto mode, and why; its steps stay held. */
    /** `blocked`: the repository setting stopped the turn before it reached the model. Older events carry only the cause. */
    'auto_mode.off': { cause: string; setting?: string | null; blocked?: boolean; settingsChanged?: boolean };
    /** Claude writes again after its API did not answer, or after Yak gave the session a new connection (`reconnected`). */
    'claude.back': { cause: ClaudeApiCause | 'reconnected'; seconds: number };
    'agent.started': ThreadAgent;
    'agent.progress': ThreadAgent;
    'agent.finished': ThreadAgent;
    /** A person's attributed action: stopping Claude or changing the queue. */
    action: { kind: 'turn.stopped' | 'queue.removed' | 'queue.steered' | 'queue.queued' | 'queue.resumed' | 'queue.reordered' | 'queue.started' | 'queue.run_next' | 'stack.stopped' | 'stack.limit' | 'stack.taken_over' | 'stack.split' | 'stack.dropped' | 'stack.rerun' | 'plan.started' | 'plan.part_changed' | 'plan.part_left_out' | 'plan.part_retried' | 'checklist.ticked' | 'checklist.cleared' | 'connection.read' | 'question.answered' | 'question.put_away' | 'thread.closed' | 'thread.renamed' | 'thread.owner_changed' | 'account.switched' | 'account.started_over' | 'review.requested' | 'walkthrough.requested' | 'preview.requested' | 'ci.fix_requested' | 'conflicts.fix_requested' | 'conflicts.found' | 'conflicts.none_left' | 'merge.continued' | 'changes.lost' | 'refresh.requested' | 'automation.run' | 'decision.chosen' | 'message.sent' | 'settings.reset' | 'settings.accepted' | ProjectActionKind; actor: PersonRef; forPerson: PersonRef | null; text: string | null; /** The earlier name on `thread.renamed`, the earlier account on `account.switched`; the ticket on a move that Linear caused, the project on a file. */ from?: string; waitedSeconds?: number; via?: ActionVia };
    /** A teammate's comment: context for the team that Claude reads and never acts on. */
    comment: { id: number; author: PersonRef; html: string; mentions: PersonRef[]; isFirst: boolean };
    /** What Yak wanted from a connection that is off in a public repo. Plain text written by the agent; never rendered as Markdown or HTML. */
    public_limit: { source: string; needed: string };
    /** A thread of its own that Yak started from this one on a person's request. Each update republishes the card and the client replaces it by `key`. */
    separate_thread: SeparateThreadData;
    /** A decision, whole: each update of it republishes the record and the client replaces it by id. */
    decision: ThreadDecision;
    /** A merge that waits for checks, whole: each change of state republishes it and the client replaces it by id. */
    armed_merge: ArmedMerge;
    /** A step of a thread's first setup began: the sandbox, the checkout of `branch` (the base), or Claude reading the request on `branch` (the thread's own). `at` is when, to the millisecond; older events have only the envelope's time. */
    setup: { step: SetupStep; branch: string | null; at?: string };
};

/** Where an action taken through a Yak tool came from: another thread, or Claude Code on the person's computer. Absent for dashboard actions. */
export type ActionVia = { source: 'thread'; threadId?: string; title?: string | null } | { source: 'device' };

export type SetupStep = 'sandbox' | 'checkout' | 'agent';

/** The thread moved between projects, or one of its files went to its project or came from there. */
export type ProjectActionKind = 'project.moved' | 'project.left' | 'project.made' | 'project.followed' | 'project.unfollowed' | 'project.left-private' | 'project.file-added' | 'project.file-updated' | 'project.file-kept-both' | 'project.file-read';

export type ThreadEventEnvelope<T extends ThreadEventType = ThreadEventType> = {
    sequence: number;
    type: T;
    data: ThreadEventDataMap[T];
    createdAt: string;
};

/** Sent instead of the envelope when it would exceed the broadcast size cap; fetch it over HTTP. */
export type ThreadEventPointer = { sequence: number; pointer: true };

export type ThreadEventState = {
    entries: TranscriptEntry[];
    streamingBlocks: Record<string, { kind: string; text: string; seen: boolean; startedAt: string }>;
    turn: { turnId: number; state: TurnState } | null;
    /** Sequence of the event that started the current turn running; null when no such event is in the feed. */
    turnStartSequence: number | null;
    thread: ThreadEventDataMap['thread'] | null;
    /** Whether the head task has questions open, from the latest `question` event; null before one arrives. */
    questionOpen: boolean | null;
    /** Latest event per sub-thread, with the sequence of its first event. */
    children: Record<string, { sequence: number; data: ChildCardData }>;
    /** Every delivered sub-thread result, in order, each with the sequence it arrived at. */
    childResults: { sequence: number; data: ChildResultData }[];
    /** Every line between the main thread and a sub-thread, in order, each with the sequence it arrived at. */
    stackMessages: { sequence: number; data: StackMessageData }[];
    /** Every attributed action, in order, each with the sequence and time it was recorded. */
    actions: { sequence: number; at: string; data: ThreadEventDataMap['action'] }[];
    /** Every comment in the order it arrived; a repeated id replaces its entry in place. */
    comments: { sequence: number; at: string; data: ThreadEventDataMap['comment'] }[];
    /** Every decision, in the order its first event arrived, with the latest record and the sequences at which its variants and its pick first showed. */
    decisions: { sequence: number; at: string; data: ThreadDecision; variantsSequence: number | null; pickSequence: number | null }[];
    /** Every armed merge, in the order its first event arrived, with its latest record. */
    armedMerges: { sequence: number; at: string; data: ArmedMerge }[];
    /** Every limit card of a public repo thread, in the order it arrived. */
    limitCards: { sequence: number; at: string; data: ThreadEventDataMap['public_limit'] }[];
    /** Every separate thread this thread started, in the order its first event arrived, with its latest card. */
    separateThreads: { sequence: number; at: string; data: SeparateThreadData }[];
    /** Every new session that ended allowances, in order. */
    endedAllowances: { sequence: number; at: string; data: ThreadEventDataMap['allowances.ended'] }[];
    /** Every report of a session without auto mode, in order. */
    autoModeOff: { sequence: number; at: string; data: ThreadEventDataMap['auto_mode.off'] }[];
    /** Every time Claude wrote again after a pause that was not its own, in order. */
    claudeBack: { sequence: number; at: string; data: ThreadEventDataMap['claude.back'] }[];
    /** Every step of the first setup that began, in order, with the time it began. */
    setup: { at: string; data: ThreadEventDataMap['setup'] }[];
    /** Latest event per added repository, keyed by slug, with the sequence of its first event. */
    repositories: Record<string, { sequence: number; data: RepositoryCardData }>;
    /** Latest `api_requests.card` per turn, keyed by turn id, at the sequence of the latest event. */
    apiRequestCards: Record<string, { sequence: number; data: ApiRequestsCardData }>;
    /** Latest state of each agent or workflow by task id, from the `agent.*` events. */
    agents: Record<string, ThreadAgent>;
    /** Every entry of each agent in order, keyed by the id its lines carry: the task id or the tool call id. */
    agentEntries: Record<string, AgentEntry[]>;
    /** How many `notes.changed` events arrived; the notes store reads again when it changes. */
    notesVersion: number;
    /** How many `api_requests.changed` events arrived; the API requests list reads again when it changes. */
    apiRequestsVersion: number;
    /** How many `hold` and `allowances.*` events arrived; the held steps and allowances read again when it changes. */
    holdVersion: number;
    /** How many `diff.updated` events arrived; the diff and the change totals read again when it changes. */
    diffVersion: number;
    connection: 'connecting' | 'live' | 'catching-up' | 'offline';
    lastSequence: number;
};
