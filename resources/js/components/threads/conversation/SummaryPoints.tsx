import { cn } from '@geocodio/console-ui';
import { ChevronDown } from 'lucide-react';
import { Prose } from '@/components/Prose';

/** How many points a folded card shows. */
const FOLDED_POINTS = 3;

/** The points of a summary card, rendered Markdown each: the first few on one line while the card is folded, all of them in full once it is open. */
export function SummaryPoints({ points, isOpen, className, testId }: { points: string[]; isOpen: boolean; className?: string; testId: string }) {
    const shown = isOpen ? points : points.slice(0, FOLDED_POINTS);
    const hiddenCount = points.length - shown.length;

    return (
        <ul className={cn('flex flex-col gap-2', className)} data-testid={testId}>
            {shown.map((html, index) => (
                <li key={index} className="flex gap-2.5">
                    <span className="mt-[9px] size-[5px] shrink-0 rounded-pill bg-faint" aria-hidden />
                    <Prose html={html} className={cn('min-w-0 flex-1 [&_p]:m-0', !isOpen && 'line-clamp-1')} />
                </li>
            ))}
            {hiddenCount > 0 && (
                <li className="flex gap-2.5 text-[13px] text-muted">
                    <span className="mt-[9px] size-[5px] shrink-0 rounded-pill bg-hair-strong" aria-hidden />
                    and {hiddenCount} more
                </li>
            )}
        </ul>
    );
}

/** The bar at the end of a summary card that opens and folds it. */
export function SummaryToggle({ isOpen, onToggle, testId }: { isOpen: boolean; onToggle: () => void; testId: string }) {
    return (
        <button
            type="button"
            onClick={onToggle}
            aria-expanded={isOpen}
            className="flex min-h-11 w-full cursor-pointer items-center justify-center gap-1.5 border-t border-hair bg-panel-2/50 text-[12.5px] text-body hover:bg-panel-2"
            data-testid={testId}
        >
            {isOpen ? 'Show less' : 'Show the full summary'}
            <ChevronDown className={cn('size-3.5 transition-[rotate] duration-150 motion-reduce:transition-none', isOpen && 'rotate-180')} aria-hidden />
        </button>
    );
}
