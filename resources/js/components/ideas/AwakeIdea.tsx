import { Button } from '@geocodio/console-ui';
import { useState } from 'react';
import type { Idea } from '@/types/ideas';
import { changeIdea } from './changeIdea';
import { IdeaCover } from './IdeaCover';
import { awakeWords, restedWords } from './ideaWords';

/** An idea whose day came. It stays on top until somebody opens it or gives it another day. */
export function AwakeIdea({ idea, onRest }: { idea: Idea; onRest: () => void }) {
    const [isOpening, setIsOpening] = useState(false);

    return (
        <li className="flex items-center gap-4 rounded-card border border-hair-strong bg-panel p-3 shadow-card max-sm:flex-wrap max-sm:gap-3" data-testid={`idea-awake-${idea.id}`}>
            <IdeaCover idea={idea} className="w-[176px] shrink-0 max-sm:w-[112px]" />
            <div className="min-w-0 flex-1">
                <p className="text-[12.5px] font-medium text-accent-text">{idea.rest !== null && awakeWords(idea.rest)}</p>
                <h2 className="mt-0.5 text-[15px] font-semibold text-body wrap-anywhere">{idea.title}</h2>
                <p className="mt-0.5 text-[12.5px] text-muted">{idea.rest !== null && restedWords(idea.rest.since)}</p>
            </div>
            <div className="flex shrink-0 items-center gap-2 max-sm:w-full max-sm:[&>button]:h-10 max-sm:[&>button]:flex-1">
                <Button variant="primary" pending={isOpening} onClick={() => changeIdea(idea.id, { action: 'open' }, { onStart: () => setIsOpening(true), onFinish: () => setIsOpening(false) })} data-testid="idea-open">Open it</Button>
                <Button onClick={onRest} disabled={isOpening} data-testid="idea-not-now">Not now</Button>
            </div>
        </li>
    );
}
