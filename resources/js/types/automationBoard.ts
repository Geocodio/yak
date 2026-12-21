import type { ActionRun } from './async';
import type { AutomationCheck, AutomationSchedule, AutomationTrigger } from './automations';

/*
 * Mirrors the array shapes of `App\Http\Resources\AutomationPageData` and of the classes in `App\Http\Resources\AutomationBoard`.
 * The docblocks there are the source of truth.
 */

export type StartMode = 'by_itself' | 'draft' | 'never';
export type OutcomeMode = 'by_itself' | 'draft' | 'never';
export type RepositoryMode = 'one' | 'list' | 'all';

export type BoardStep = { step: string; settings: Record<string, unknown> };

export type BoardCard = {
    id: string;
    /** What the card shows, as one key. It goes back with "Turn on" and "Try it now". */
    revision: string;
    name: string;
    prompt: string;
    builtIn: { key: string; label: string; description: string; when: string } | null;
    isActive: boolean;
    isDraft: boolean;
    isPrivate: boolean;
    isMine: boolean;
    canEdit: boolean;
    pausedReason: string | null;
    createdBy: string | null;
    nextRunAt: string | null;
    trigger: AutomationTrigger | 'event';
    schedule: AutomationSchedule | null;
    timezone: string | null;
    check: { connectionName: string | null; tool: string; everyMinutes: number; rule: Partial<AutomationCheck['rule']> } | null;
    eventTrigger: { kinds: string[]; batch: string; filters: Record<string, unknown> } | null;
    repositoryMode: RepositoryMode;
    repositories: string[];
    repositoryNotes: Record<string, string>;
    startMode: StartMode;
    outcomes: Record<string, OutcomeMode>;
    steps: BoardStep[];
    tell: { id: number; name: string }[];
    allowedWrites: string[];
    dailyLimit: number;
    model: string | null;
    effort: string | null;
    version: { number: number; count: number } | null;
    setupProblem: { title: string; text: string } | null;
};

export type GuardrailKey = 'runs_per_day' | 'threads_per_run' | 'open_at_once' | 'merge_rate_closed' | 'merge_rate_window' | 'same_work_days' | 'failure_pause' | 'attention_days' | 'event_batch';
export type GuardrailValue = number | string;

export type RepositoryLimits = { runs_per_day?: number; open_at_once?: number };

export type BoardGuardrails = {
    values: Record<string, GuardrailValue>;
    defaults: Record<string, GuardrailValue>;
    ceilings: Record<string, number>;
    overrides: Record<string, GuardrailValue>;
    /** Limits a repository has of its own; a missing key follows the automation. */
    repositoryLimits: Record<string, RepositoryLimits>;
    customized: string[];
    prBudgets: Record<string, number>;
};

export type MemoryVersion = { number: number; content: string; characters: number; at: string; by: string | null; runId: number | null };

export type BoardMemory = {
    limit: number;
    repositories: string[];
    versions: Record<string, MemoryVersion | null>;
    /** The run that is working in the repository, and may change its memory: the editor is read only while it works. */
    lockedBy: Record<string, { runId: number; threadId: string | null }>;
};

export type MemoryEdit = { number: number; repository: string; by: string | null; at: string; before: string; beforeId: number | null; after: string };

export type StartedThread = {
    id: string | null;
    title: string | null;
    key: string | null;
    kind: 'fix' | 'research';
    isOpen: boolean;
    pullRequest: { number: number; url: string | null; state: 'open' | 'merged' | 'closed' } | null;
};

export type RunDraft = { id: string; kind: string; title: string; state: 'waiting' | 'started' | 'skipped' | 'expired'; skipReason: string | null };

export type RunMemory = { seenId: number | null; seenNumber: number | null; savedNumber: number | null; before: string; after: string; note: string | null };

export type BoardRun = {
    id: number;
    state: 'waiting' | 'running' | 'quiet' | 'result' | 'failed' | 'skipped';
    isAsking: boolean;
    at: string;
    repository: string | null;
    headline: string | null;
    versionNumber: number | null;
    threadId: string | null;
    threads: StartedThread[];
    drafts: RunDraft[];
    memory: RunMemory | null;
    /** How the script step ended. `output` is null on older runs and for a viewer who may not read the run. */
    script: { exitCode: number; output: string | null } | null;
};

export type BoardDraft = { id: string; kind: string; title: string; why: string | null; key: string | null; expiresAt: string; runId: number | null };

export type BoardSuggestion = { id: string; setting: string; from: unknown; to: unknown; why: string; evidence: string | null; runId: number | null; at: string };

export type BoardEffect = {
    id: number;
    kind: string;
    label: string;
    subject: string | null;
    subjectType: string;
    summary: string | null;
    at: string;
    runId: number | null;
    canUndo: boolean;
    undoneAt: string | null;
    undoRun: ActionRun | null;
};

export type BoardVersion = {
    id: number;
    number: number;
    at: string;
    by: string | null;
    note: string | null;
    parentNumber: number | null;
    sourceRunId: number | null;
    isCurrent: boolean;
    card: Record<string, unknown>;
};

export type BoardCounts = {
    days: number;
    runs: number;
    wentOn: number;
    stopped: number;
    started: number;
    pullRequests: number;
    merged: number;
    open: number;
    closed: number;
    asked: number;
    memoryRuns: number;
    memoryPeople: string[];
};

export type ReadingSeries = { name: string; unit: string | null; points: { at: string; value: number; runId: number | null }[] };
export type PullRequestMarker = { number: number; title: string | null; url: string | null; state: 'open' | 'merged' | 'closed'; at: string };
export type BoardValue = { series: ReadingSeries[]; markers: PullRequestMarker[] };
export type BoardCost = { month: number | null; byRun: Record<string, number | null> };

export type BoardOptions = { repositories: string[]; people: { id: number; name: string }[] };

/** Props of `Automations/Show`. `counts`, `value` and `cost` are deferred: absent until the second request answers. */
export type AutomationBoardProps = {
    automation: BoardCard;
    guardrails: BoardGuardrails;
    memory: BoardMemory;
    memoryEdits: MemoryEdit[];
    runs: BoardRun[];
    drafts: BoardDraft[];
    suggestions: BoardSuggestion[];
    effects: BoardEffect[];
    versions: BoardVersion[];
    options: BoardOptions;
    counts?: BoardCounts;
    value?: BoardValue;
    /** Null for a person who may not see the cost. */
    cost?: BoardCost | null;
};
