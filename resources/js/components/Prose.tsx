import { cn } from '@geocodio/console-ui';
import { memo, useMemo } from 'react';

/**
 * React writes `innerHTML` again whenever the `__html` object is new, even for the same string, which recreates every
 * image and drops a selection. The object is kept while the html stays the same, and the block skips re-rendering.
 */
export const Prose = memo(function Prose({ html, className }: { html: string; className?: string }) {
    const markup = useMemo(() => ({ __html: html }), [html]);

    return <div className={cn('prose prose-sm max-w-none text-body', className)} dangerouslySetInnerHTML={markup} />;
});
