import { cn } from '@geocodio/console-ui';

const LINE = 'block rounded-[2px] bg-hair-strong';

/** A sketch of a report page: a title bar, a few lines of text and a small table. It stands in for a screenshot. */
export function ReportThumbnail({ isSmall = false, className }: { isSmall?: boolean; className?: string }) {
    const line = isSmall ? 'h-[2px]' : 'h-[3px]';

    return (
        <span aria-hidden className={cn('flex shrink-0 flex-col overflow-hidden rounded-[6px] border border-hair bg-white', isSmall ? 'w-[46px] gap-[3px] px-1 py-[5px]' : 'aspect-[3/4] gap-[5px] px-[9px] py-2.5', className)}>
            <span className={cn('block w-[78%] rounded-[2px] bg-[#2b2a26]', isSmall ? 'h-1' : 'h-[7px]')} />
            <span className={cn(LINE, line)} />
            <span className={cn(LINE, line, 'w-[85%]')} />
            <span className={cn(LINE, line, 'w-3/5')} />
            {!isSmall && (
                <span className="mt-[3px] grid grid-cols-[1fr_2fr_1fr] gap-[3px]">
                    {Array.from({ length: 15 }, (_, index) => (
                        <span key={index} className={cn('block h-1 rounded-[2px]', index < 3 ? 'bg-accent opacity-55' : 'bg-hair-strong')} />
                    ))}
                </span>
            )}
            <span className={cn(LINE, line, !isSmall && 'mt-1')} />
            {!isSmall && <span className={cn(LINE, line, 'w-[70%]')} />}
        </span>
    );
}
