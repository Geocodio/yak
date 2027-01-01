import { cn } from '@geocodio/console-ui';

/** The words of the step that runs now, with a shine that sweeps across them. A block: beside other words it stands in a flex row. */
export function Sheen({ words, className }: { words: string; className?: string }) {
    return (
        <span className={cn('activity-sheen min-w-0', className)}>
            {words}
            <span className="activity-sheen-window" data-words={words} aria-hidden />
        </span>
    );
}
