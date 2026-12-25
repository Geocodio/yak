import { cn } from '@geocodio/console-ui';
import type { GroupedEntry } from '@/components/viewMenu/groupedRows';

/** The line of a table that starts a group: the first level in bold, the second as a quiet label under it. */
export function GroupHeadingRow({ heading, columns }: { heading: Extract<GroupedEntry<never>, { kind: 'heading' }>; columns: number }) {
    return (
        <tr className="max-md:block" data-testid={`group-heading-${heading.level}`}>
            <th
                scope="rowgroup"
                colSpan={columns}
                className={cn('px-2 text-left max-md:block max-md:px-0', heading.level === 0 ? 'pt-5 pb-1.5 text-[13px] font-semibold text-body' : 'pt-3 pb-1 text-[12px] font-normal text-muted', heading.isMono && 'font-mono text-[12px]')}
            >
                {heading.title}
                {heading.count !== null && <span className="tnum ml-2 font-sans text-[12px] font-normal text-muted">{heading.count}</span>}
            </th>
        </tr>
    );
}
