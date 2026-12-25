import { Menu, cn, toast } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { Moon, MoreHorizontal, Wind } from 'lucide-react';
import { useState } from 'react';
import { show } from '@/routes/threads';
import type { Idea } from '@/types/ideas';
import { changeIdea } from './changeIdea';
import { IdeaCover } from './IdeaCover';
import { firstName, stateWords } from './ideaWords';

/** One idea: its picture, its title and one short state. The whole card opens the thread. */
export function IdeaCard({ idea, onRest, onChanged, className }: { idea: Idea; onRest: () => void; onChanged: () => void; className?: string }) {
    const [isPending, setIsPending] = useState(false);
    const dot = idea.asks !== null ? 'bg-accent' : idea.isWorking ? 'bg-info' : null;

    const letGo = () =>
        changeIdea(idea.id, { action: 'let_go' }, {
            onStart: () => setIsPending(true),
            onSuccess: () => {
                toast.success('Let go', { description: idea.title, durationMs: 10_000, action: { label: 'Undo', onClick: () => changeIdea(idea.id, { action: 'bring_back' }, { onSuccess: onChanged }) } });
                onChanged();
            },
            onFinish: () => setIsPending(false),
        });

    return (
        <li className={cn('group relative flex min-w-0 flex-col gap-2 rounded-card', isPending && 'opacity-60', className)} aria-busy={isPending || undefined} data-testid={`idea-${idea.id}`} data-state={idea.state}>
            <IdeaCover idea={idea} className="transition-shadow group-hover:shadow-card motion-reduce:transition-none" />
            <div className="flex min-w-0 items-start gap-1 pl-0.5">
                <div className="min-w-0 flex-1">
                    <h2 className="truncate text-[13.5px] font-semibold text-body" title={idea.title}>
                        {/* The link covers the card, and the menu lies above it. */}
                        <Link href={show.url(idea.id)} className="after:absolute after:inset-0 after:rounded-card focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-offset-2 focus-visible:after:outline-brand">{idea.title}</Link>
                    </h2>
                    <p className="flex min-w-0 items-center gap-1.5 text-[12.5px] text-muted" data-testid="idea-state">
                        {dot !== null && <span aria-hidden className={cn('size-2 shrink-0 rounded-pill', dot)} />}
                        <span className="truncate">{idea.ownerName !== null && `${firstName(idea.ownerName)} · `}{stateWords(idea)}</span>
                    </p>
                </div>
                <Menu
                    trigger={<MoreHorizontal size={15} aria-hidden />}
                    aria-label={`Actions for ${idea.title}`}
                    align="end"
                    disabled={isPending}
                    className="relative z-[1] size-7 shrink-0 justify-center border-0 bg-transparent p-0 text-muted shadow-none hover:bg-panel-2 hover:text-body max-lg:size-10"
                    items={[
                        { key: 'rest', label: 'Let it rest', icon: <Moon size={14} />, onSelect: onRest, testId: 'idea-menu-rest' },
                        { key: 'let-go', label: 'Let it go', icon: <Wind size={14} />, onSelect: letGo, testId: 'idea-menu-let-go' },
                    ]}
                    data-testid="idea-menu"
                />
            </div>
        </li>
    );
}
