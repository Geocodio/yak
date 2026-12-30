import { Button, Skeleton, cn } from '@geocodio/console-ui';
import { Link, router } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { useEffect, useState } from 'react';
import { show } from '@/routes/threads';
import type { Idea } from '@/types/ideas';
import { changeIdea } from './changeIdea';
import { Fold } from '@/components/Fold';
import { useContentEntrance } from '@/lib/useContentEntrance';

/** "2 ideas let go": folded until the person asks for them, because they are done with. */
export function LetGoIdeas({ count, ideas, onChanged }: { count: number; ideas: Idea[] | undefined; onChanged: () => void }) {
    const [isOpen, setIsOpen] = useState(false);
    const [hasFailed, setHasFailed] = useState(false);
    const [pendingId, setPendingId] = useState<string | null>(null);

    const load = () => {
        setHasFailed(false);
        router.reload({ only: ['letGo', 'letGoCount'], onFinish: (visit) => setHasFailed(!visit.completed) });
    };

    // A full reload, as after bringing one back, drops the list; it loads again while it is open.
    useEffect(() => {
        if (isOpen && ideas === undefined) {
            load();
        }
    }, [isOpen, ideas]);

    const entrance = useContentEntrance(isOpen && ideas === undefined && !hasFailed);

    if (count === 0) {
        return null;
    }

    return (
        <section className="mt-10" data-testid="ideas-let-go">
            <button type="button" aria-expanded={isOpen} onClick={() => setIsOpen(!isOpen)} className="flex min-h-9 items-center gap-1 rounded-control px-1 text-[13px] text-muted hover:text-body" data-testid="ideas-let-go-toggle">
                <ChevronRight size={14} aria-hidden className={cn('transition-[rotate] duration-150 motion-reduce:transition-none', isOpen && 'rotate-90')} />
                {count} {count === 1 ? 'idea' : 'ideas'} let go
            </button>
            <Fold isOpen={isOpen}>
                {hasFailed && ideas === undefined && <p className="px-1 py-2 text-[13px] text-muted" role="alert">Could not load them. <button type="button" onClick={load} className="text-accent-text underline underline-offset-2">Try again</button></p>}
                {!hasFailed && ideas === undefined && <div className="mt-1 grid gap-2" role="status" aria-label="Loading">{Array.from({ length: Math.min(count, 3) }, (_, index) => <Skeleton key={index} className="h-10 w-full" />)}</div>}
                {ideas !== undefined && (
                    <ul className={cn('mt-1 divide-y divide-hair border-y border-hair', entrance)}>
                        {ideas.map((idea) => (
                            <li key={idea.id} className="flex min-h-11 items-center gap-3 px-1 py-1.5">
                                <Link href={show.url(idea.id)} className="min-w-0 flex-1 truncate text-[13.5px] text-body hover:underline" title={idea.title}>{idea.title}</Link>
                                <Button
                                    variant="tertiary"
                                    pending={pendingId === idea.id}
                                    aria-label={`Bring back ${idea.title}`}
                                    onClick={() => changeIdea(idea.id, { action: 'bring_back' }, { onStart: () => setPendingId(idea.id), onSuccess: onChanged, onFinish: () => setPendingId(null) })}
                                    data-testid={`idea-bring-back-${idea.id}`}
                                >
                                    Bring it back
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
            </Fold>
        </section>
    );
}
