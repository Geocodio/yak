import { cn } from '@geocodio/console-ui';
import { LEGEND, RUN_KINDS, stripSlots, stripSummary, type MarkKind } from './automationText';
import type { AutomationRunMark } from '@/types/automations';
import { formatAgo } from '@/lib/format';

export const KIND_CLASS: Record<MarkKind, string> = {
    quiet: 'bg-[color-mix(in_srgb,var(--idle)_38%,var(--panel))]',
    found: 'bg-ok',
    failed: 'bg-fail',
    skipped: 'bg-transparent shadow-[inset_0_0_0_1px_var(--border-strong)]',
    busy: 'bg-info animate-pulse motion-reduce:animate-none',
};

/** The last 24 runs as one strip, oldest on the left. A slot without a run is a faint fill, so it differs from the outline of a stopped run and the strip never changes width. */
export function RunStrip({ runs, className }: { runs: AutomationRunMark[]; className?: string }) {
    if (runs.length === 0) {
        return (
            <span role="img" aria-label={stripSummary(runs)} className={cn('flex h-4 items-center', className)} data-testid="automation-run-strip">
                <i className="block h-px w-full bg-hair" />
            </span>
        );
    }

    return (
        <span role="img" aria-label={stripSummary(runs)} className={cn('flex h-4 gap-0.5', className)} data-testid="automation-run-strip">
            {stripSlots(runs).map((run, index) => {
                const meaning = run === null ? null : RUN_KINDS[run.state];

                return (
                    <i
                        key={run?.id ?? `empty-${index}`}
                        title={run === null || meaning === null ? 'No run yet' : `${meaning.label}, ${formatAgo(run.at)}${run.headline ? `: ${run.headline}` : ''}`}
                        className={cn('block min-w-0 flex-1 rounded-[2px] transition-colors duration-150 motion-reduce:transition-none', meaning === null ? 'bg-panel-2' : KIND_CLASS[meaning.kind])}
                    />
                );
            })}
        </span>
    );
}

/** What the colours of the strips mean, in words. */
export function RunLegend() {
    return (
        <div className="mt-3 hidden flex-wrap gap-x-4 gap-y-1 px-1 text-[12px] text-faint @4xl:flex" data-testid="automation-legend">
            <span>Last 24 runs:</span>
            {LEGEND.map(({ kind, label }) => (
                <span key={kind} className="inline-flex items-center gap-1.5">
                    <i className={cn('block h-3 w-2 rounded-[2px]', KIND_CLASS[kind])} aria-hidden="true" />
                    {label}
                </span>
            ))}
        </div>
    );
}
