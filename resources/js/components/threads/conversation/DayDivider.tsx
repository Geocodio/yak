import { formatDayLabel } from '@/lib/format';

/** Marks where the conversation crosses into a new local calendar day. */
export function DayDivider({ iso }: { iso: string }) {
    return (
        <div className="flex items-center gap-3 text-[11px] font-medium text-muted" data-testid="thread-day-divider">
            <span className="h-px flex-1 bg-hair" />
            {formatDayLabel(iso)}
            <span className="h-px flex-1 bg-hair" />
        </div>
    );
}
