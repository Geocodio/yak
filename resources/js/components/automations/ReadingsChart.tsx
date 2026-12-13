import { cn } from '@geocodio/console-ui';
import { formatAgo } from '@/lib/format';
import type { AutomationCheck, AutomationReading } from '@/types/automations';

/** The numbers a check read, oldest on the left. A bar is in the accent colour when that run found something. */
export function ReadingsChart({ readings, rule }: { readings: AutomationReading[]; rule: AutomationCheck['rule'] }) {
    const limit = rule.kind === 'change' ? null : rule.value;
    const top = Math.max(...readings.map((reading) => reading.value), limit ?? 0);
    const height = (value: number) => (top <= 0 ? 0 : Math.max(2, (value / top) * 100));
    const last = readings[readings.length - 1];

    return (
        <figure className="m-0 mt-3" data-testid="automation-readings">
            <div
                role="img"
                aria-label={`The last ${readings.length} numbers, from ${readings[0].value} to ${last.value}${limit === null ? '' : `. The limit is ${limit}`}`}
                className="relative flex h-20 items-end gap-1"
            >
                {limit !== null && limit > 0 && <span className="absolute inset-x-0 border-t border-dashed border-hair-strong" style={{ bottom: `${height(limit)}%` }} />}
                {readings.map((reading, index) => (
                    <span
                        key={`${reading.at}-${index}`}
                        title={`${reading.value}, ${formatAgo(reading.at)}`}
                        className={cn('relative min-w-0 flex-1 rounded-t-[3px]', reading.isFound ? 'bg-accent' : 'bg-[color-mix(in_srgb,var(--idle)_38%,var(--panel))]')}
                        style={{ height: `${height(reading.value)}%` }}
                    />
                ))}
            </div>
            <figcaption className="mt-1.5 flex justify-between gap-3 text-[11.5px] text-faint">
                <span>{formatAgo(readings[0].at)}</span>
                {limit !== null && <span>Limit {limit}</span>}
                <span className="tnum">Now {last.value}</span>
            </figcaption>
        </figure>
    );
}
