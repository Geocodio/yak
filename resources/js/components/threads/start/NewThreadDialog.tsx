import { Dialog, Sheet, cn } from '@geocodio/console-ui';
import { X } from 'lucide-react';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { useKeyboardOffset } from '@/lib/useKeyboardOffset';
import type { NewThreadPageData } from '@/types/threads';
import type { StartMode } from './startDraft';
import { StartThreadPanel } from './StartThreadPanel';

/** Room the sheet leaves at the top, under the status bar, so it reads as a sheet over the page. */
const TOP_GAP = 'env(safe-area-inset-top) + 0.5rem';

/** New thread: a dialog on desktop, and below `lg` a bottom sheet that rides above the on-screen keyboard. */
export function NewThreadDialog({
    open,
    onOpenChange,
    initialPrompt,
    initialMode,
    initialRepository,
    initialPullRequest,
    ...data
}: Omit<NewThreadPageData, 'emailToYakAddress'> & { open: boolean; onOpenChange: (open: boolean) => void; initialPrompt?: string; initialMode?: StartMode; initialRepository?: string; initialPullRequest?: { repo: string; number: number } }) {
    const isDesktop = useMediaQuery('(min-width: 1024px)');
    const keyboardOffset = useKeyboardOffset();
    const panel = (isSheet: boolean) => (
        <StartThreadPanel {...data} initialRepository={initialRepository} initialDescription={initialPrompt} initialMode={initialMode} initialPullRequest={initialPullRequest} reloadOnly={['newThread']} autoFocus isEmbedded isSheet={isSheet} onStarted={() => onOpenChange(false)} onDismiss={() => onOpenChange(false)} />
    );

    if (isDesktop) {
        return (
            <Dialog open={open} onOpenChange={onOpenChange} title="New thread" hideTitle width="w-[min(660px,100vw)]" className="overflow-hidden rounded-xl p-0" data-testid="new-thread-dialog">
                {panel(false)}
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
            <div className="flex min-h-0 flex-1 flex-col overflow-y-auto overscroll-contain">{panel(true)}</div>
        </Sheet>
    );
}
