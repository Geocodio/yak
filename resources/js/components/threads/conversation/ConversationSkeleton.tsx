import { Skeleton, cn } from '@geocodio/console-ui';

/**
 * Stands in for the conversation while its history loads. It fades in only after a moment, so a thread that loads fast never flashes it.
 */
export function ConversationSkeleton() {
    return (
        <div aria-hidden className="relative z-[1] mx-auto flex max-w-[760px] flex-col gap-7 pt-2 dock-view-enter [animation-delay:150ms]" data-testid="thread-conversation-loading">
            {['w-3/5', 'w-4/5', 'w-2/3'].map((width) => (
                <div key={width} className="flex gap-3">
                    <Skeleton className="size-6 shrink-0 rounded-full" />
                    <div className="flex flex-1 flex-col gap-2 pt-1">
                        <Skeleton className="h-3 w-24" />
                        <Skeleton className={cn('h-3', width)} />
                        <Skeleton className="h-3 w-2/5" />
                    </div>
                </div>
            ))}
        </div>
    );
}
