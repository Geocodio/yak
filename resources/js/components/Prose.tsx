import { cn } from '@geocodio/console-ui';
import { createContext, memo, useContext, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { MediaLightbox } from '@/components/tasks/MediaLightbox';
import { linkSharedImages } from '@/components/threads/files/sharedFiles';
import { showDiagrams, type Diagram } from '@/lib/diagrams';
import { linkLinearIssues } from '@/lib/linearIssues';
import { useLookRevision } from '@/look/lookStore';
import type { LinearMentions, SharedFile } from '@/types/threads';

/** Shared files by name, so an image Claude wrote by its bare name loads and any other file becomes a link. Empty outside a thread. */
export const SharedImagesContext = createContext<ReadonlyMap<string, Pick<SharedFile, 'kind' | 'url'>>>(new Map());

/** What turns a Linear ticket's name into a link. Null outside a thread, and while Linear's team keys are not known. */
export const LinearMentionsContext = createContext<LinearMentions | null>(null);

/**
 * React writes `innerHTML` again whenever the `__html` object is new, even for the same string, which recreates every
 * image and drops a selection. The object is kept while the linked html stays the same, and the block skips re-rendering.
 * While `isStreaming`, a diagram stays text: half of its source would draw a wrong one.
 */
export const Prose = memo(function Prose({ html, className, isStreaming = false }: { html: string; className?: string; isStreaming?: boolean }) {
    const sharedImages = useContext(SharedImagesContext);
    const linearMentions = useContext(LinearMentionsContext);
    const linked = linkLinearIssues(linkSharedImages(html, sharedImages), linearMentions);
    const markup = useMemo(() => ({ __html: linked }), [linked]);

    const look = useLookRevision();
    const box = useRef<HTMLDivElement>(null);
    const [opened, setOpened] = useState<Diagram | null>(null);

    // Before the paint, so a diagram that is already drawn does not flash its text when the html is written again.
    useLayoutEffect(() => (box.current === null || isStreaming ? undefined : showDiagrams(box.current, look, setOpened)), [markup, look, isStreaming]);

    return (
        <>
            <div ref={box} className={cn('prose prose-sm max-w-none text-body', className)} dangerouslySetInnerHTML={markup} />
            {opened !== null && (
                <MediaLightbox
                    media={[{ id: 0, kind: 'diagram', url: opened.url, thumbUrl: null, caption: 'Diagram', width: opened.width }]}
                    index={0}
                    onOpenChange={(isOpen) => !isOpen && setOpened(null)}
                    onIndexChange={() => undefined}
                />
            )}
        </>
    );
});
