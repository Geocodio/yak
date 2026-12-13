import { cn } from '@geocodio/console-ui';
import { ChevronRight } from 'lucide-react';
import type { ReactNode, Ref } from 'react';
import { formatSeconds } from '@/lib/formatSeconds';

/**
 * One line that stands for more: an icon, the words, a little meta text on the right and a chevron. The whole line is
 * the button. It starts on the text column of the messages, and its hover surface reaches a little past both ends, so
 * icons and times of all lines stay on one edge.
 */
export function FoldLine({ icon, children, meta, isOpen, onToggle, bodyId, className, ref, testId }: { icon: ReactNode; children: ReactNode; meta?: ReactNode; isOpen: boolean; onToggle: () => void; bodyId?: string; className?: string; ref?: Ref<HTMLButtonElement>; testId?: string }) {
    return (
        <button
            ref={ref}
            type="button"
            aria-expanded={isOpen}
            aria-controls={isOpen ? bodyId : undefined}
            onClick={onToggle}
            className={cn('-mx-2 flex min-h-[34px] w-[calc(100%+16px)] cursor-pointer items-center gap-2.5 @max-[34rem]:gap-3 rounded-lg px-2 py-1 text-left text-[13.5px] text-body transition-colors duration-150 hover:bg-panel-2 max-sm:min-h-10 motion-reduce:transition-none', className)}
            data-testid={testId}
        >
            {icon}
            <span className="min-w-0 flex-1 truncate">{children}</span>
            <span className="tnum flex shrink-0 items-center gap-2 text-[12px] whitespace-nowrap text-faint">
                {meta}
                <ChevronRight size={14} className={cn('shrink-0 transition-transform duration-150 motion-reduce:transition-none', isOpen && 'rotate-90')} aria-hidden />
            </span>
        </button>
    );
}

/** `42s`, `5 min` or `1h 5m`. */
export const turnTime = (seconds: number): string => formatSeconds(seconds).replace(/^(\d+)m$/, '$1 min');

/** A clock time inside a line; the full date is its title, because a line is one button and holds no tooltip of its own. */
export function LineTime({ at }: { at: string }) {
    return (
        <time dateTime={at} title={new Date(at).toLocaleString()}>
            {new Date(at).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}
        </time>
    );
}
