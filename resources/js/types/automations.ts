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

/** An automation on the personal account of somebody else: a viewer may turn it off and delete it, and learns no more. */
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
    /** The numbers that the check as it is now read in those runs, oldest first. Empty for a person who may not use the connection. */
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
    automations: (AutomationRow | NameOnlyAutomation)[];
    picker: NewThreadPageData['picker'];
    repositories: string[];
    publicRepositories: string[];
    connections: AutomationConnection[];
    people: { id: number; name: string }[];
    /** The page of the built-in Sentry row. */
    sentryUrl: string;
    /** Flashed once after turning on a call automation. */
    callUrl: string | null;
};
