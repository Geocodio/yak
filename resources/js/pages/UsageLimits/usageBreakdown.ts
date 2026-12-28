import type { UsageGroup, UsagePeriod, UsageShare } from '@/types/usageLimits';

export const PERIODS = [7, 14, 35] as const;
export const DEFAULT_DAYS = 14;
export const PAGE_SIZE = 10;
export const MAX_ITEMS = 200;

export const GROUPS: { key: UsageGroup; label: string; color: string; item: string }[] = [
    { key: 'deep', label: 'Deep reviews', color: 'var(--brand)', item: 'Pull request' },
    { key: 'fast', label: 'Fast reviews', color: 'color-mix(in oklab, var(--brand) 45%, var(--panel))', item: 'Pull request' },
    { key: 'thread', label: 'Thread work', color: 'var(--accent)', item: 'Thread' },
    { key: 'setup', label: 'Setup', color: 'var(--text-3)', item: 'Repository setup' },
    { key: 'ask', label: 'Ask Yak', color: 'var(--ask)', item: 'Only yours are listed' },
];

export const periodLabel = (days: number): string => (days % 7 === 0 && days > 14 ? `${days / 7} weeks` : `${days} days`);

export const usd = (amount: number): string => `$${amount.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

export type BreakdownRow = { key: UsageGroup; label: string; color: string; runs: number; costUsd: number; perRun: number | null; percent: number };

export type Breakdown = { total: number; runs: number; rows: BreakdownRow[] };

/** The kinds of work of one account over one period, each with its share of the total. */
export function breakdownFor(periods: UsagePeriod[], accountId: number, days: number): Breakdown {
    const period = periods.find((entry) => entry.accountId === accountId && entry.days === days);
    const total = GROUPS.reduce((sum, group) => sum + (period?.groups[group.key].costUsd ?? 0), 0);

    const rows = GROUPS.map((group) => {
        const { runs, costUsd } = period?.groups[group.key] ?? { runs: 0, costUsd: 0 };

        return { key: group.key, label: group.label, color: group.color, runs, costUsd, perRun: runs > 0 ? costUsd / runs : null, percent: total > 0 ? Math.round((costUsd / total) * 100) : 0 };
    }).filter((row) => row.key !== 'ask' || row.runs > 0); // Nobody asks while Ask Yak is off.

    return { total, runs: rows.reduce((sum, row) => sum + row.runs, 0), rows };
}

/** The account to open on: the first with any usage in the default period, else the first. */
export function firstBusyAccount(periods: UsagePeriod[], accountIds: number[]): number | null {
    return accountIds.find((id) => breakdownFor(periods, id, DEFAULT_DAYS).total > 0) ?? accountIds[0] ?? null;
}

export type ShareBar = UsageShare & { width: number; percent: number };

/** Bars scaled to the largest share, with each share's percent of the whole. */
export function shareBars(shares: UsageShare[]): ShareBar[] {
    const total = shares.reduce((sum, share) => sum + share.costUsd, 0);
    const largest = Math.max(0, ...shares.map((share) => share.costUsd));

    return shares.map((share) => ({ ...share, width: largest > 0 ? (share.costUsd / largest) * 100 : 0, percent: total > 0 ? Math.round((share.costUsd / total) * 100) : 0 }));
}

export const nextLimit = (limit: number, itemCount: number): number | null => (limit < itemCount && limit < MAX_ITEMS ? Math.min(limit + PAGE_SIZE, MAX_ITEMS) : null);
