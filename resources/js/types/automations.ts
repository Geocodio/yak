import type { Appearance } from '@/types/claudeAccounts';
import type { NewThreadPageData } from '@/types/threads';

export type AutomationTrigger = 'time' | 'call' | 'check';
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

export type AutomationConnection = {
    id: number;
    name: string;
    slug: string;
    tools: { name: string; description: string; isRead: boolean }[];
};

/** Props of `Automations/Index`. */
export type AutomationsPageProps = {
    automations: (AutomationRow | NameOnlyAutomation)[];
    builtIns: BuiltInAutomationRow[];
    picker: NewThreadPageData['picker'];
    /** The shared account that an automation for the team gets without a choice, by repository; the empty key is for none. */
    teamAccountIds: Record<string, number | null>;
    repositories: string[];
    publicRepositories: string[];
    connections: AutomationConnection[];
    people: { id: number; name: string }[];
    /** Flashed once after turning on a call automation. */
    callUrl: string | null;
};
