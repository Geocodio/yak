import type { Appearance } from '@/types/claudeAccounts';

export type AutomationTrigger = 'time' | 'call' | 'check' | 'event';
export type AutomationRunState = 'waiting' | 'running' | 'quiet' | 'result' | 'failed' | 'skipped';

export type AutomationSchedule = {
    every: 'hour' | 'day' | 'weekday' | 'week' | 'month';
    at?: string;
    /** The days of a weekly schedule, Monday is 1. */
    daysOfWeek?: number[];
    /** The single day of a schedule that was saved with one. */
    dayOfWeek?: number;
    dayOfMonth?: number;
};

export type AutomationCheck = {
    connectionId: number;
    connectionName: string | null;
    tool: string;
    arguments: Record<string, unknown>;
    path: string;
    everyMinutes: number;
    rule: { kind: 'above' | 'below' | 'change'; value: number; window: number };
};

/** One mark of the strip of the last 24 runs. `threadId` is the public id of the thread, null while there is none. */
export type AutomationRunMark = {
    id: number;
    state: AutomationRunState;
    headline: string | null;
    at: string;
    threadId: string | null;
};

export type AutomationReading = { at: string; value: number; isFound: boolean };

/** A private automation of somebody else: a viewer may turn it off and delete it, and learns no more. */
export type NameOnlyAutomation = { id: string; name: string; isActive: boolean; createdBy: string | null; isNameOnly: true };

/** Mirrors the array shape of `App\Http\Resources\AutomationRowData`. */
export type AutomationRow = {
    isNameOnly?: undefined;
    id: string;
    /** What the card shows, as one key. It goes back with "Turn on" and "Try it now", which are refused when it is old. */
    revision: string;
    name: string;
    prompt: string;
    trigger: AutomationTrigger;
    schedule: AutomationSchedule | null;
    timezone: string | null;
    check: AutomationCheck | null;
    repository: string | null;
    /** Every repository the automation works in. Empty with a mode of `all`. */
    repositories: string[];
    repositoryMode: 'one' | 'list' | 'all';
    /** The value of the built-in job it is, null for one that a person made. */
    builtIn: string | null;
    claudeAccountId: number | null;
    /** The choice of its person: only they see it and its threads, or the whole team does. */
    isPrivate: boolean;
    isMine: boolean;
    /** Whether the viewer may keep it to themselves. */
    canMakePrivate: boolean;
    /** What the next run uses. `account` is null when there is none, or when it is the personal account of somebody else. */
    runsOn: { account: (Appearance & { id: number; name: string; isSystem: boolean }) | null; model: string | null; effort: string | null };
    model: string | null;
    effort: string | null;
    tell: { id: number; name: string }[];
    /** Connection tools that change something and were allowed by name, as `slug.tool`. */
    allowedWrites: string[];
    dailyLimit: number;
    isActive: boolean;
    isDraft: boolean;
    pausedReason: string | null;
    nextRunAt: string | null;
    /** Null for a time: the browser writes it, in the clock and the time zone of the viewer. */
    triggerText: string | null;
    /** True once a call automation has a secret address. The address itself is only sent once, as `callUrl`, when it is turned on. */
    hasCallAddress: boolean;
    createdBy: string | null;
    lastResult: AutomationRunMark | null;
    runs: AutomationRunMark[];
    /** The numbers that the check as it is now read in those runs, oldest first. Empty for a person who may not use the connection. */
    readings: AutomationReading[];
    canEdit: boolean;
};

/** A job that Yak starts by itself on every install. Mirrors the array shape of `App\Http\Resources\BuiltInAutomationData`. */
export type SentryPolicyValues = {
    minimumLevel: 'warning' | 'error' | 'fatal';
    eventCount: number;
    window: '1h' | '1d' | '1w' | '30d';
    dailyLimit: number;
    includeBacklog: boolean;
};

export type SentryAlertSummary = { activeCount: number; failedCount: number; repositoryCount: number; isConfigured: boolean };

export type BuiltInAutomationRow = {
    id: string;
    name: string;
    description: string;
    trigger: AutomationTrigger;
    triggerText: string;
    /** What it does without asking anybody. */
    may: string[];
    isActive: boolean;
    /** Where to connect what the job needs, null when it is connected. */
    setUpUrl: string | null;
    /** Where the job has something to work on. */
    repositories: { slug: string; isExcluded: boolean }[];
    runs: AutomationRunMark[];
    lastResult: AutomationRunMark | null;
    canEdit: boolean;
    /** The global Sentry policy and the state of Yak's Sentry alerts; null on every other job. */
    sentryPolicy: SentryPolicyValues | null;
    sentryAlertSummary: SentryAlertSummary | null;
};

/** One thing that waits for the viewer. Mirrors `App\Http\Resources\AutomationNeedsYouData`. */
export type NeedsYouItem = {
    id: string;
    kind: 'question' | 'drafts' | 'suggestions' | 'paused';
    automationId: string;
    automationName: string;
    text: string;
    count: number;
    at: string;
    /** The thread to answer in, for a question the viewer may open. */
    threadId: string | null;
};

/** A setup run that has not drawn an automation yet. Mirrors `App\Http\Resources\AutomationSetupRunData`. */
export type SetupRun = { threadId: string; state: 'drawing' | 'waiting' | 'failed'; startedAt: string; step: string | null };

/** Props of `Automations/Index`. */
export type AutomationsPageProps = {
    automations: (AutomationRow | NameOnlyAutomation)[];
    /** Built-in jobs that have an automation row: they open on the board like any other. */
    builtInRows: (AutomationRow | NameOnlyAutomation)[];
    /** Built-in jobs that have no automation of their own yet. */
    builtIns: BuiltInAutomationRow[];
    needsYou: NeedsYouItem[];
    settingUp: SetupRun[];
    hasRepositories: boolean;
    /** Flashed once after turning on a call automation. */
    callUrl: string | null;
};

/** A field of a proposal that the setup run wrote: the value, and why. Mirrors what `AutomationProposal` stores in `automations.proposal`. */
type Reasoned<Value> = { value: Value; reason: string | null };

export type AutomationProposal = {
    trigger?: Reasoned<null>;
    schedule?: Reasoned<null>;
    tell?: Reasoned<null>;
    repos?: Reasoned<{ mode: 'one' | 'list' | 'all'; slugs: string[] }>;
    steps?: Reasoned<{ step: string; settings?: Record<string, unknown>; reason: string | null }[]>;
    /** The level is null when only the proposal knew it: the automation keeps the kind and the mode. */
    outcomes?: Reasoned<{ level: string | null; kind: string; mode: 'by_itself' | 'draft' | 'never'; reason: string | null }[]>;
    write_tools_wanted?: Reasoned<{ name: string; reason: string | null }[]>;
    guardrails?: Reasoned<Record<string, number | string>>;
    memory?: Reasoned<string>;
    evidence?: Reasoned<{ ref: string; line: string }[]>;
};
