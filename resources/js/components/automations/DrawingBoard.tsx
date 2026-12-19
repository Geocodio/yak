import { cn } from '@geocodio/console-ui';

/**
 * The shape of the board that Yak draws, as boxes. At rest it is a faint outline that says what is coming; while Yak draws,
 * the boxes appear one by one and the middle one breathes. Reduced motion shows the finished outline.
 */
export function DrawingBoard({ isDrawing, className }: { isDrawing: boolean; className?: string }) {
    const box = (index: number, height: string, isCenter = false) => (
        <span
            key={index}
            className={cn(
                'block rounded-lg border',
                height,
                isDrawing ? 'border-hair-strong bg-panel shadow-card row-enter' : 'border-dashed border-hair bg-panel-2/60',
                isDrawing && isCenter && 'animate-pulse motion-reduce:animate-none',
            )}
            style={isDrawing ? { animationDelay: `${index * 140}ms` } : undefined}
        />
    );
    const link = (index: number) => (
        <span
            key={`link-${index}`}
            className={cn('h-px w-3 self-center sm:w-6', isDrawing ? 'bg-hair-strong row-enter' : 'bg-hair')}
            style={isDrawing ? { animationDelay: `${index * 140 + 90}ms` } : undefined}
        />
    );

    return (
        <div className={cn('mx-auto flex w-full max-w-[420px] items-stretch justify-center', className)} aria-hidden="true" data-testid="drawing-board">
            <div className="grid flex-1 content-center gap-2">{[box(0, 'h-9'), box(1, 'h-9')]}</div>
            {link(1)}
            <div className="grid flex-[1.25] content-center">{box(2, 'h-[88px]', true)}</div>
            {link(3)}
            <div className="grid flex-1 content-center gap-2">{[box(4, 'h-7'), box(5, 'h-7'), box(6, 'h-7')]}</div>
        </div>
    );
}
