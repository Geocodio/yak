import { cn } from '@geocodio/console-ui';

/** Yak works: two small ridges, and the one behind rises and sinks. `isStill` is the same mark once the work is done. */
export function RidgeMark({ size = 16, isStill = false, className }: { size?: number; isStill?: boolean; className?: string }) {
    return (
        <svg className={cn('ridge-mark', isStill && 'is-still', className)} width={size} height={size} viewBox="0 0 16 16" strokeLinejoin="round" strokeLinecap="round" aria-hidden="true">
            <path className="ridge-mark-back" d="M4.2 13L9.6 3.2L14.8 13" strokeWidth="1.3" />
            <path className="ridge-mark-front" d="M1.2 13L5.2 7.4L7.4 10.2L9 8.8L12 13Z" strokeWidth="1.4" />
        </svg>
    );
}
