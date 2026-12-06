import { useEffect, useState } from 'react';
import type { ThreadNote } from '@/types/thread-notes';

/** How long the dot names its note before it goes quiet. */
const LABEL_MILLISECONDS = 1800;

/** The quiet dot on code Claude wrote for a note. Alone it reads `from note 2`; with others it says who asked. */
export function NoteMark({ note, isLayerOn }: { note: Pick<ThreadNote, 'number' | 'author'>; isLayerOn: boolean }) {
    const [isLabelShown, setIsLabelShown] = useState(true);
    const text = isLayerOn && note.author !== null ? `asked by ${note.author.firstName}` : `from note ${note.number}`;

    useEffect(() => {
        const timer = window.setTimeout(() => setIsLabelShown(false), LABEL_MILLISECONDS);

        return () => window.clearTimeout(timer);
    }, []);

    return (
        <span className="inline-flex items-center gap-1 align-middle font-sans text-[11px] text-muted" title={text} data-testid="note-mark" data-person-colour={isLayerOn ? (note.author?.colour ?? undefined) : undefined}>
            <span className="size-[7px] rounded-full bg-accent" aria-hidden />
            <span className="note-mark-label" style={{ opacity: isLabelShown ? 1 : 0 }}>
                {text}
            </span>
        </span>
    );
}
