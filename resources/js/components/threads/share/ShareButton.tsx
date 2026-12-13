import { Share2 } from 'lucide-react';
import { useState } from 'react';
import type { ThreadData } from '@/types/threads';
import { ShareThreadDialog } from './ShareThreadDialog';

/** The look of the header's buttons that are an icon alone. */
export const HEADER_ICON_BUTTON = 'inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-[8px] border border-hair bg-panel text-muted transition-colors duration-150 hover:bg-panel-2 hover:text-body motion-reduce:transition-none';

export function ShareButton({ thread }: { thread: ThreadData }) {
    const [isOpen, setIsOpen] = useState(false);

    if (!thread.canShare) {
        return null;
    }

    return (
        <>
            <button type="button" aria-label="Share" title="Share" onClick={() => setIsOpen(true)} className={HEADER_ICON_BUTTON} data-testid="share-button">
                <Share2 size={14} aria-hidden />
            </button>
            {isOpen && <ShareThreadDialog thread={thread} onClose={() => setIsOpen(false)} />}
        </>
    );
}
