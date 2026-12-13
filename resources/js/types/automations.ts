import type { Appearance } from '@/types/claudeAccounts';
import type { NewThreadPageData } from '@/types/threads';

export type AutomationTrigger = 'time' | 'call' | 'check';
export type AutomationRunState = 'waiting' | 'running' | 'quiet' | 'result' | 'failed' | 'skipped';

export type AutomationSchedule = {
    every: 'hour' | 'day' | 'weekday' | 'week' | 'month';
    at?: string;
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

/** Mirrors the array shape of `App\Http\Resources\AutomationRowData`. */
export type AutomationRow = {
    id: string;
    name: string;
    prompt: string;
    trigger: AutomationTrigger;
    schedule: AutomationSchedule | null;
    timezone: string | null;
    check: AutomationCheck | null;
    repository: string | null;
    claudeAccountId: number | null;
    /** What the next run uses, for the person it acts for. `account` is null when it is the personal account of somebody else. */
    runsOn: { isPrivate: boolean; account: (Appearance & { id: number; name: string }) | null; model: string | null; effort: string | null };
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
    triggerText: string;
    /** True once a call automation has a secret address. The address itself is only sent once, as `callUrl`, when it is turned on. */
    hasCallAddress: boolean;
    createdBy: string | null;
    lastResult: AutomationRunMark | null;
    runs: AutomationRunMark[];
    /** The numbers a check read in those runs, oldest first. Empty for a person who may not use the connection. */
    readings: AutomationReading[];
    canEdit: boolean;
};

export type AutomationConnection = {
    id: number;
    name: string;
    slug: string;
    tools: { name: string; description: string; isRead: boolean }[];
};

/** Props of `Automations/Index`. */
export type AutomationsPageProps = {
    automations: AutomationRow[];
    picker: NewThreadPageData['picker'];
    repositories: string[];
    connections: AutomationConnection[];
    people: { id: number; name: string }[];
    /** The page of the built-in Sentry row. */
    sentryUrl: string;
    /** Flashed once after turning on a call automation. */
    callUrl: string | null;
    /** Flashed after "Try it now": the public id of the thread that started, or null. */
    startedThreadId: string | null;
};
