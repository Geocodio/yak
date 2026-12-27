import { Dialog, Sheet, Skeleton, cn } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { X } from 'lucide-react';
import { JobFailure } from '@/components/async/JobFailure';
import { repositoryIn } from '@/components/ideas/screen/ideaScreen';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { newMethod as newThread } from '@/routes/threads';
import { useKeyboardOffset } from '@/lib/useKeyboardOffset';
import type { SharedProps } from '@/types/shared';
import type { SharedFile } from '@/types/threads';
import type { StartMode } from './startDraft';
import { StartThreadPanel } from './StartThreadPanel';

/** Room the sheet leaves at the top, under the status bar, so it reads as a sheet over the page. */
const TOP_GAP = 'env(safe-area-inset-top) + 0.5rem';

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
 * New thread: a dialog on desktop, and below `lg` a bottom sheet that rides above the on-screen keyboard. The sheet answers
 * the tap at once and fills when the data is there; the dialog waits for it, so it does not change its size.
 */
export function NewThreadDialog({
    open,
    onOpenChange,
    initialPrompt,
    initialMode,
    initialRepository,
    initialPullRequest,
    idea,
    data,
    loading,
    onRetry,
}: { data: SharedProps['newThread']; loading: 'loading' | 'failed' | null; onRetry: () => void; open: boolean; onOpenChange: (open: boolean) => void; initialPrompt?: string; initialMode?: StartMode; initialRepository?: string; initialPullRequest?: { repo: string; number: number }; /** The prompt is the text of an idea: it names the repository, and the person picks one when it names none they can use. */ idea?: { isPrivate: boolean; files: SharedFile[] } }) {
    const isDesktop = useMediaQuery('(min-width: 900px)');
    const keyboardOffset = useKeyboardOffset();
    const failure = <JobFailure title="Could not load the form" message="Check your connection and try again." onRetry={onRetry} />;
    const isReady = data !== undefined && loading === null;
    const panel = (isSheet: boolean) => isReady && (
        <StartThreadPanel {...data} {...(idea === undefined ? {} : { ideaFiles: idea.files, defaultRepo: null, defaultVisibility: idea.isPrivate ? 'private' as const : data.defaultVisibility })} initialRepository={idea === undefined ? initialRepository : repositoryIn(initialPrompt ?? '', data.repos)} initialDescription={initialPrompt} initialMode={initialMode} initialPullRequest={initialPullRequest} reloadOnly={['newThread']} autoFocus isEmbedded isSheet={isSheet} onStarted={() => onOpenChange(false)} onDismiss={() => onOpenChange(false)} />
    );

    if (isDesktop) {
        return (
            <Dialog open={open && (isReady || loading === 'failed')} onOpenChange={onOpenChange} title="New thread" hideTitle width="w-[min(660px,100vw)]" className="overflow-hidden rounded-xl p-0" data-testid="new-thread-dialog">
                {loading === 'failed' ? <div className="p-4">{failure}</div> : panel(false)}
            </Dialog>
        );
    }

    // While the keyboard is up the sheet takes all the room above it, so the text and Start both stay in view.
    const isKeyboardUp = keyboardOffset > 0;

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
                maxHeight: `calc(100dvh - ${TOP_GAP} - ${keyboardOffset}px)`,
                height: isKeyboardUp ? `calc(100dvh - ${TOP_GAP} - ${keyboardOffset}px)` : undefined,
            }}
            data-testid="new-thread-dialog"
        >
            <div className="flex items-center justify-between px-4 pb-1">
                <span aria-hidden="true" className="text-[15px] font-semibold text-body">New thread</span>
                <button type="button" onClick={() => onOpenChange(false)} aria-label="Close" className="-mr-2 inline-flex size-11 cursor-pointer items-center justify-center rounded-[10px] text-muted hover:bg-panel-2 hover:text-body" data-testid="new-thread-close">
                    <X size={18} aria-hidden="true" />
                </button>
            </div>
            <div className="flex min-h-0 flex-1 flex-col overflow-y-auto overscroll-contain">
                {loading === 'failed' ? (
                    <div className="px-4 pt-2">{failure}</div>
                ) : isReady ? (
                    <>
                        {data.hasLinear && idea === undefined && <Link href={newThread.url()} onClick={() => onOpenChange(false)} className="flex min-h-11 items-center px-4 text-[13px] font-medium text-accent-text" data-testid="new-thread-linear">Start from a Linear ticket</Link>}
                        {panel(true)}
                    </>
                ) : <FormSkeleton />}
            </div>
        </Sheet>
    );
}
