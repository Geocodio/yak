import type { AccountColorName, AccountIconName, AccountStatus } from '@/types/claudeAccounts';

/** The latest reading of one limit window of an account. */
export type UsageMeter = {
    percent: number;
    resetsAt: string;
    status: string;
    recordedAt: string;
    isReset: boolean;
};

export type UsageWeek = {
    startsAt: string;
    endsAt: string;
    /** Percent of the weekly limit used, over 100 when an early reset gave more. */
    used: number;
    isCurrent: boolean;
    limitReached: boolean;
    waitMinutes: number;
};

export type UsageWindow = {
    startsAt: string;
    endsAt: string;
    lastReadAt: string;
    peak: number;
    limitReached: boolean;
    waitMinutes: number;
    weeklyAfter: number | null;
};

export type UsagePace = { runsOutAt: string | null; endPercent: number | null };

/** Mirrors the array shape documented on App\Http\Resources\UsageLimitsData. */
export type UsageAccount = {
    id: number;
    name: string;
    icon: AccountIconName;
    color: AccountColorName;
    isShared: boolean;
    status: AccountStatus;
    blockedThreads: number | null;
    readAt: string | null;
    hasFiveHour: boolean;
    current: { fiveHour: UsageMeter | null; sevenDay: UsageMeter | null; fable: UsageMeter | null };
    pace: UsagePace | null;
    weeks: UsageWeek[];
    windows: UsageWindow[];
    weeklySeries: { at: string; percent: number }[];
    /** When a shared account at its limit resets, so a person can cover it until then; null when it is covered or not at a limit. */
    coverUntil: string | null;
    cover: { accountName: string; ownerName: string; isMine: boolean; until: string; canStop: boolean } | null;
    /** The shared accounts this account of the person's covers now. */
    covering: { sharedName: string; until: string }[];
};

export type UsageLimitsPage = {
    now: string;
    historyDays: number;
    firstSampleAt: string | null;
    hasOwnAccount: boolean;
    /** The person's own accounts that can cover a shared one. */
    coverAccountIds: number[];
    accounts: UsageAccount[];
    breakdown: UsagePeriod[];
    /** Only sent on the partial reload that opens a row of the breakdown. */
    usageDetail?: UsageDetail;
};

export type Threshold = 75 | 90 | 100;

export type UsageGroup = 'deep' | 'fast' | 'thread' | 'setup' | 'ask';

export type UsageTotals = { runs: number; costUsd: number };

/** Mirrors the Period shape of App\Services\ClaudeAccounts\UsageBreakdown. */
export type UsagePeriod = { accountId: number; days: number; groups: Record<UsageGroup, UsageTotals> };

export type UsageShare = { name: string; costUsd: number };

export type UsageItem = { title: string; detail: string; url: string | null; costUsd: number; lastAt: string };

/** Mirrors the Detail shape of App\Services\ClaudeAccounts\UsageBreakdown. */
export type UsageDetail = { accountId: number; group: UsageGroup; days: number; byPart: UsageShare[] | null; byModel: UsageShare[]; items: UsageItem[]; itemCount: number };
