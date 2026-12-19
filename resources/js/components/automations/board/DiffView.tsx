import { cn } from '@geocodio/console-ui';
import { useMemo } from 'react';
import { diffChipText, diffStats, foldDiff, lineDiff } from './diff.ts';

/** A line diff of two texts: added lines green, removed lines red, long unchanged stretches folded into one row. */
export function DiffView({ before, after, className, label, context = 1 }: { before: string; after: string; className?: string; label: string; context?: number }) {
    const rows = useMemo(() => foldDiff(lineDiff(before, after), context), [before, after, context]);

    if (rows.length === 0) {
        return <p className={cn('text-[13px] text-muted', className)}>Nothing changed.</p>;
    }

    return (
        <div role="table" aria-label={label} className={cn('overflow-hidden rounded-card border border-hair font-mono text-[12px] leading-[1.6]', className)} data-testid="diff">
            {rows.map((row, index) =>
                row.kind === 'fold' ? (
                    <div key={`fold-${index}`} role="row" className="bg-panel-2/60 px-2.5 py-0.5 text-center text-[11px] text-faint">{row.hidden} unchanged line{row.hidden === 1 ? '' : 's'}</div>
                ) : (
                    <div key={`${row.kind}-${index}`} role="row" data-kind={row.kind} className={cn('flex gap-2 px-2.5', row.kind === 'add' && 'bg-ok-soft', row.kind === 'del' && 'bg-fail-soft text-muted')}>
                        <span aria-hidden="true" className="w-4 shrink-0 text-right text-faint tabular-nums">{row.newNumber ?? row.oldNumber}</span>
                        <span aria-hidden="true" className="w-3 shrink-0 text-faint">{row.kind === 'add' ? '+' : row.kind === 'del' ? '−' : ''}</span>
                        <span role="cell" className="min-w-0 flex-1 whitespace-pre-wrap break-words">
                            {row.kind !== 'ctx' && <span className="sr-only">{row.kind === 'add' ? 'Added: ' : 'Removed: '}</span>}
                            {row.text === '' ? ' ' : row.text}
                        </span>
                    </div>
                ),
            )}
        </div>
    );
}

/** `Memory +3 −1`: what a run did to the file, or null when it changed nothing. */
export function DiffChip({ before, after }: { before: string; after: string }) {
    const text = useMemo(() => diffChipText(diffStats(lineDiff(before, after))), [before, after]);

    return text === null ? null : <span className="tabular-nums">{text}</span>;
}
