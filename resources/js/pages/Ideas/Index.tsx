import { Head, InfiniteScroll, usePoll } from '@inertiajs/react';
import { PageHeader, Spinner } from '@geocodio/console-ui';
import { useState } from 'react';
import { AwakeIdea } from '@/components/ideas/AwakeIdea';
import { IdeaBox } from '@/components/ideas/IdeaBox';
import { IdeaCard } from '@/components/ideas/IdeaCard';
import { LetGoIdeas } from '@/components/ideas/LetGoIdeas';
import { RestDialog } from '@/components/ideas/RestDialog';
import { AppLayout } from '@/layouts/AppLayout';
import { pollInfiniteScroll } from '@/lib/pollInfiniteScroll';
import { useRowEntrance } from '@/lib/useRowEntrance';
import type { Idea, IdeasPageProps } from '@/types/ideas';
import type { PageProps } from '@/types/shared';

export default function Index({ awake, ideas, letGoCount, letGo }: PageProps<IdeasPageProps>) {
    usePoll(15000, pollInfiniteScroll(['ideas', 'awake', 'letGoCount']));

    const [resting, setResting] = useState<Idea | null>(null);
    /** Grows after each change, so the list starts again from its first page, as the server sent it. */
    const [generation, setGeneration] = useState(0);
    const restart = () => setGeneration((current) => current + 1);
    // A refresh in the background adds to the pages on screen, so an idea that woke up meanwhile may still be in them.
    const awakeIds = awake.map((idea) => idea.id);
    const listed = ideas.data.filter((idea) => !awakeIds.includes(idea.id));
    const entranceClass = useRowEntrance(listed.map((idea) => idea.id));
    const isEmpty = awake.length === 0 && listed.length === 0;

    return (
        <AppLayout>
            <Head title="Ideas" />
            <PageHeader crumbs={['Ideas']} />

            <div className="flex-1 overflow-auto p-4 sm:p-5">
                <div className="mx-auto w-full max-w-[1100px] pb-10" data-testid="ideas-page">
                    <div className="mx-auto w-full max-w-[620px]"><IdeaBox /></div>
                    {isEmpty && letGoCount === 0 && <p className="mx-auto mt-3 max-w-[620px] px-1 text-center text-[13.5px] text-muted" data-testid="ideas-empty">Write one sentence. Yak shows you the idea as a page to look at and try.</p>}

                    {awake.length > 0 && (
                        <ul className="mt-6 grid gap-2.5" aria-label="Back today" data-testid="ideas-awake">
                            {awake.map((idea) => <AwakeIdea key={idea.id} idea={idea} onRest={() => setResting(idea)} />)}
                        </ul>
                    )}

                    {listed.length > 0 && (
                        <InfiniteScroll
                            key={generation}
                            preserveUrl
                            data="ideas"
                            className="mt-7"
                            loading={() => <div className="flex items-center justify-center gap-2 py-6 text-[12px] text-muted"><Spinner size="sm" />Loading more ideas…</div>}
                        >
                            <ul className="grid grid-cols-[repeat(auto-fill,minmax(min(100%,150px),1fr))] gap-x-4 gap-y-6 sm:grid-cols-[repeat(auto-fill,minmax(220px,1fr))]" aria-label="Ideas" data-testid="ideas-list">
                                {listed.map((idea) => <IdeaCard key={idea.id} idea={idea} onRest={() => setResting(idea)} onChanged={restart} className={entranceClass(idea.id)} />)}
                            </ul>
                        </InfiniteScroll>
                    )}

                    <LetGoIdeas count={letGoCount} ideas={letGo} onChanged={restart} />
                </div>
            </div>
            {resting !== null && <RestDialog idea={resting} onClose={() => setResting(null)} onRested={restart} />}
        </AppLayout>
    );
}
