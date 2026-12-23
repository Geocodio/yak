import { cn } from '@geocodio/console-ui';
import { createContext, memo, useContext, useMemo } from 'react';
import { linkSharedImages } from '@/components/threads/files/sharedFiles';
import { linkLinearIssues } from '@/lib/linearIssues';
import type { LinearMentions, SharedFile } from '@/types/threads';

/** Shared files by name, so an image Claude wrote by its bare name loads and any other file becomes a link. Empty outside a thread. */
export const SharedImagesContext = createContext<ReadonlyMap<string, Pick<SharedFile, 'kind' | 'url'>>>(new Map());

/** What turns a Linear ticket's name into a link. Null outside a thread, and while Linear's team keys are not known. */
export const LinearMentionsContext = createContext<LinearMentions | null>(null);

/**
 * React writes `innerHTML` again whenever the `__html` object is new, even for the same string, which recreates every
 * image and drops a selection. The object is kept while the linked html stays the same, and the block skips re-rendering.
 */
export const Prose = memo(function Prose({ html, className }: { html: string; className?: string }) {
    const sharedImages = useContext(SharedImagesContext);
    const linearMentions = useContext(LinearMentionsContext);
    const linked = linkLinearIssues(linkSharedImages(html, sharedImages), linearMentions);
    const markup = useMemo(() => ({ __html: linked }), [linked]);

    return <div className={cn('prose prose-sm max-w-none text-body', className)} dangerouslySetInnerHTML={markup} />;
});
