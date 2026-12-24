import { cn } from '@geocodio/console-ui';
import { useState } from 'react';
import type { Idea } from '@/types/ideas';

/** The picture of an idea. Without one, or when it does not load, the title stands on a calm background. */
export function IdeaCover({ idea, className }: { idea: Pick<Idea, 'title' | 'coverUrl' | 'state'>; className?: string }) {
    const [failedUrl, setFailedUrl] = useState<string | null>(null);
    const isShown = idea.coverUrl !== null && failedUrl !== idea.coverUrl;

    return (
        <span className={cn('relative flex aspect-[8/5] w-full items-center justify-center overflow-hidden rounded-card border border-hair bg-panel-2', className)}>
            {isShown ? (
                <img src={idea.coverUrl ?? undefined} alt="" loading="lazy" onError={() => setFailedUrl(idea.coverUrl)} className={cn('size-full object-cover object-top', idea.state === 'resting' && 'opacity-45')} data-testid="idea-cover" />
            ) : (
                <span aria-hidden className={cn('line-clamp-3 px-4 text-center text-[15px] leading-snug font-medium text-balance wrap-anywhere', idea.state === 'resting' ? 'text-faint' : 'text-muted')} data-testid="idea-cover-title">{idea.title}</span>
            )}
        </span>
    );
}
