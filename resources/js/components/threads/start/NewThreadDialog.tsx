import { Dialog, Sheet, Skeleton, cn } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { SquareCheck, X } from 'lucide-react';
import { useContentEntrance } from '@/lib/useContentEntrance';
import { JobFailure } from '@/components/async/JobFailure';
import { repositoryIn } from '@/components/ideas/screen/ideaScreen';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { newMethod as newThread } from '@/routes/threads';
import { useIsKeyboardUp, useKeyboardOffset } from '@/lib/useKeyboardOffset';
import type { PickedTicket } from '@/types/linear';
import type { ProjectRef } from '@/types/projects';
import type { SharedProps } from '@/types/shared';
import type { IdeaStart } from '@/types/threads';
import type { StartMode } from './startDraft';
import { StartThreadPanel } from './StartThreadPanel';

/** Room the sheet leaves at the top, under the status bar, so it reads as a sheet over the page. */
const TOP_GAP = 'env(safe-area-inset-top) + 0.5rem';

/** The same room while the keyboard is up. iOS can move the page up to a field, and then the visible part starts lower than the page. */
const KEYBOARD_HEIGHT = 'calc(var(--visible-bottom) - max(var(--visible-top), env(safe-area-inset-top)) - 0.5rem)';

/** The shape of the form while its data loads. It fades in after a moment, so a fast answer never flashes it. */
function FormSkeleton() {
    return (
        <div role="status" className="dock-view-enter flex flex-1 flex-col gap-3 px-4 pt-2 pb-[max(1rem,env(safe-area-inset-bottom))] [animation-delay:150ms]" data-testid="new-thread-loading">
            <span className="sr-only">Loading the form…</span>
            <Skeleton className="h-4 w-4/5" />
            <Skeleton className="h-4 w-3/5" />
            <div className="mt-auto flex gap-2">
                <Skeleton className="h-9 w-40" />
                <Skeleton className="h-9 w-32" />
            </div>
            <Skeleton className="h-11 w-full" />
        </div>
    );
}

/**
 * New thread: a dialog on desktop, and below `lg` a bottom sheet that rides above the on-screen keyboard. Both open at once,
 * with the shape of the form until its data is there.
 */
export function NewThreadDialog({
    open,
    onOpenChange,
    initialPrompt,
    initialMode,
    initialRepository,
    initialPullRequest,
    initialProject,
    pickedTicket,
    onTicketDrop,
    idea,
    data,
    openingCount,
    hasFailed,
    onRetry,
}: { data: SharedProps['newThread']; /** Tells one opening from the next, so each starts with a form of its own. */ openingCount: number; /** The data did not load; it matters only while there is none. */ hasFailed: boolean; onRetry: () => void; open: boolean; onOpenChange: (open: boolean) => void; initialPrompt?: string; initialMode?: StartMode; initialRepository?: string; initialPullRequest?: { repo: string; number: number }; initialProject?: ProjectRef; pickedTicket?: PickedTicket; onTicketDrop: () => void; /** The prompt is the text of an idea: it names the repository, and the person picks one when it names none they can use. */ idea?: IdeaStart }) {
    const isDesktop = useMediaQuery('(min-width: 900px)');
    const keyboardOffset = useKeyboardOffset();
    const isKeyboardUp = useIsKeyboardUp();
    const entrance = useContentEntrance(data === undefined && !hasFailed);
    const failure = <JobFailure title="Could not load the form" message="Check your connection and try again." onRetry={onRetry} />;
    const panel = (isSheet: boolean) => data !== undefined && (
        <StartThreadPanel key={openingCount} {...data} {...(idea === undefined ? {} : { idea, defaultRepo: null, defaultVisibility: idea.isPrivate ? 'private' as const : data.defaultVisibility })} initialRepository={idea === undefined ? initialRepository : repositoryIn(initialPrompt ?? '', data.repos)} initialDescription={initialPrompt} initialMode={initialMode} initialPullRequest={initialPullRequest} initialProject={initialProject} pickedTicket={pickedTicket} onTicketDrop={onTicketDrop} reloadOnly={['newThread']} autoFocus isEmbedded isSheet={isSheet} onStarted={() => onOpenChange(false)} onDismiss={() => onOpenChange(false)} />
    );

    if (isDesktop) {
        return (
            <Dialog open={open} onOpenChange={onOpenChange} title="New thread" hideTitle width="w-[min(660px,100vw)]" className="overflow-hidden rounded-xl p-0" data-testid="new-thread-dialog">
                {data !== undefined ? panel(false) : hasFailed ? <div className="p-4">{failure}</div> : <div className="flex min-h-[286px] flex-col pt-2"><FormSkeleton /></div>}
            </Dialog>
        );
    }

    // While the keyboard is up the sheet takes all the room above it, so the text and Start both stay in view.
    return (
        <Sheet
            open={open}
            onOpenChange={onOpenChange}
            side="bottom"
            title="New thread"
            hideTitle
            className={cn('rounded-t-[18px] px-0 pt-2', !isKeyboardUp && 'min-h-[66dvh]')}
            style={{
                marginBottom: keyboardOffset,
                maxHeight: isKeyboardUp ? KEYBOARD_HEIGHT : `calc(100dvh - ${TOP_GAP})`,
                height: isKeyboardUp ? KEYBOARD_HEIGHT : undefined,
            }}
            data-testid="new-thread-dialog"
        >
            <div className="flex items-center justify-between px-4 pb-1">
                <span aria-hidden="true" className="text-[15px] font-semibold text-body">New thread</span>
                {data?.hasLinear && idea === undefined && (
                    <Link href={`${newThread.url()}#linear-tickets`} onClick={() => onOpenChange(false)} aria-label="Start from a Linear ticket" className="relative mr-3 ml-auto inline-flex h-8 items-center gap-1.5 rounded-[9px] border border-hair pr-[11px] pl-[9px] text-[13px] font-medium text-body after:absolute after:-inset-y-1.5 after:inset-x-0 hover:bg-panel-2" data-testid="new-thread-linear">
                        <SquareCheck size={15} aria-hidden="true" />
                        Linear ticket
                    </Link>
                )}
                <button type="button" onClick={() => onOpenChange(false)} aria-label="Close" className="-mr-2 inline-flex size-11 cursor-pointer items-center justify-center rounded-[10px] text-muted hover:bg-panel-2 hover:text-body" data-testid="new-thread-close">
                    <X size={18} aria-hidden="true" />
                </button>
            </div>
            <div className={cn('flex min-h-0 flex-1 flex-col overflow-y-auto overscroll-contain', entrance)}>
                {data !== undefined ? panel(true) : hasFailed ? <div className="px-4 pt-2">{failure}</div> : <FormSkeleton />}
            </div>
        </Sheet>
    );
}
