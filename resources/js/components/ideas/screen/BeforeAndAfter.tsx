import { cn } from '@geocodio/console-ui';
import { useState } from 'react';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { raw } from '@/routes/shared-files';
import type { SharedFile } from '@/types/threads';
import { pageName } from './ideaScreen';

/** Two versions of one page side by side, and one at a time where there is no room for two. */
export function BeforeAndAfter({ file, version }: { file: SharedFile; version: number }) {
    const isNarrow = useMediaQuery('(max-width: 639px)');
    const [shown, setShown] = useState<'Before' | 'After'>('After');
    const panes = ([['Before', version - 1], ['After', version]] as const).filter(([label]) => !isNarrow || label === shown);

    return (
        <div className="flex min-h-0 flex-1 flex-col gap-2 bg-app p-3" data-testid="before-and-after">
            {isNarrow && (
                <div role="group" aria-label="Version shown" className="flex self-center rounded-control bg-panel-2 p-0.5">
                    {(['Before', 'After'] as const).map((label) => (
                        <button key={label} type="button" aria-pressed={shown === label} onClick={() => setShown(label)} className={cn('h-10 cursor-pointer rounded-control px-4 text-[13px]', shown === label ? 'bg-panel font-medium text-body shadow-sm' : 'text-muted')}>{label}</button>
                    ))}
                </div>
            )}
            <div className={cn('grid min-h-0 flex-1 gap-3', !isNarrow && 'grid-cols-2')}>
                {panes.map(([label, shownVersion]) => (
                    <figure key={label} className="m-0 flex min-w-0 flex-col overflow-hidden rounded-card border border-hair bg-panel">
                        <figcaption className="border-b border-hair px-3 py-1.5 text-[12.5px] text-muted"><b className="font-medium text-body">{label}</b>, version {shownVersion}</figcaption>
                        {/* The same sandbox as the picture itself: the page runs in an origin of its own. */}
                        <iframe src={raw.url({ publicId: file.id }, { query: { version: shownVersion } })} sandbox="allow-scripts" referrerPolicy="same-origin" title={`${pageName(file)}, version ${shownVersion}`} className="min-h-0 w-full flex-1 border-0 bg-white" />
                    </figure>
                ))}
            </div>
        </div>
    );
}
