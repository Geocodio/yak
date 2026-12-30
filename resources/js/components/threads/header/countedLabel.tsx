import type { ReactNode } from 'react';

/** The label of a menu item with a count behind it. `Menu` types labels as strings but renders whatever it is given. */
export function countedLabel(label: string, count: ReactNode, testId?: string): string {
    return (
        <span className="flex min-w-0 items-center gap-3">
            <span className="min-w-0 flex-1 truncate">{label}</span>
            <span className="text-[12px] text-muted tabular-nums empty:hidden" data-testid={testId}>{count}</span>
        </span>
    ) as unknown as string;
}
