import { Dialog } from '@base-ui/react/dialog';
import { X } from 'lucide-react';
import { useRef, useState } from 'react';
import { variantFiles, variantsHead } from '@/threads/decisions/decisionWords';
import { FloatingBoxContainer } from '@/threads/notes/FloatingBox';
import type { ThreadNotesHandle } from '@/threads/notes/useThreadNotes';
import type { ShownVariants, ThreadDecision } from '@/types/thread-decisions';
import type { SharedFile, ThreadData } from '@/types/threads';
import { VariantsView } from './VariantsView';

type Props = {
    thread: ThreadData;
    decision: ThreadDecision;
    sharedFiles: SharedFile[];
    notes: ThreadNotesHandle;
    isLayerOn: boolean;
    isWorking: boolean;
    onShownChange: (shown: ShownVariants | null) => void;
    onClose: () => void;
};

/** Both variants over the whole window, where two desktop pages have the most room. */
export function CompareWindow({ thread, decision, sharedFiles, notes, isLayerOn, isWorking, onShownChange, onClose }: Props) {
    const [popup, setPopup] = useState<HTMLDivElement | null>(null);
    const closeButton = useRef<HTMLButtonElement>(null);

    const change = (isOpen: boolean, details: Dialog.Root.ChangeEventDetails): void => {
        // The view hears Escape itself: it first ends the placing of a note, and only then closes the window.
        if (details.reason === 'escape-key') {
            details.cancel();
            details.allowPropagation();
        } else if (!isOpen) {
            onClose();
        }
    };

    return (
        <Dialog.Root open onOpenChange={change}>
            <Dialog.Portal>
                <Dialog.Popup ref={setPopup} initialFocus={closeButton} className="fixed inset-0 z-50 flex flex-col bg-app pt-[env(safe-area-inset-top)] pb-[env(safe-area-inset-bottom)] outline-none transition-opacity duration-200 data-starting-style:opacity-0 motion-reduce:transition-none" data-testid="compare-window">
                    <FloatingBoxContainer.Provider value={popup}>
                        <VariantsView
                            isWindow
                            thread={thread}
                            decision={decision}
                            files={variantFiles(decision, sharedFiles)}
                            notes={notes}
                            isLayerOn={isLayerOn}
                            isWorking={isWorking}
                            onShownChange={onShownChange}
                            onEscape={onClose}
                            lead={<Dialog.Title title={variantsHead(decision)} className="min-w-0 flex-1 truncate text-[13px] font-medium text-body max-sm:sr-only">{variantsHead(decision)}</Dialog.Title>}
                            trail={(
                                <Dialog.Close ref={closeButton} aria-label="Close" title="Close" className="inline-flex size-7 shrink-0 cursor-pointer items-center justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body max-sm:size-9" data-testid="compare-window-close">
                                    <X size={15} aria-hidden />
                                </Dialog.Close>
                            )}
                        />
                    </FloatingBoxContainer.Provider>
                </Dialog.Popup>
            </Dialog.Portal>
        </Dialog.Root>
    );
}
