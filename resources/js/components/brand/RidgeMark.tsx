import { cn } from '@geocodio/console-ui';

const LAYER = { viewBox: '0 0 16 16', strokeLinejoin: 'round', strokeLinecap: 'round', 'aria-hidden': true } as const;

/**
 * Yak works: two small ridges, and the one behind rises and sinks. `isStill` is the same mark once the work is done.
 * Each ridge is an svg of its own, because the browser cannot move a shape inside one without drawing the page again.
 */
export function RidgeMark({ size = 16, isStill = false, className }: { size?: number; isStill?: boolean; className?: string }) {
    return (
        <span className={cn('ridge-mark', isStill && 'is-still', className)} style={{ width: size, height: size }}>
            <svg className="ridge-mark-back" {...LAYER}>
                <path d="M4.2 13L9.6 3.2L14.8 13" strokeWidth="1.3" />
            </svg>
            <svg className="ridge-mark-front" {...LAYER}>
                <path d="M1.2 13L5.2 7.4L7.4 10.2L9 8.8L12 13Z" strokeWidth="1.4" />
            </svg>
        </span>
    );
}
