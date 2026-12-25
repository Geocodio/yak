import { usePage } from '@inertiajs/react';
import { Lightbulb, Loader2, TriangleAlert } from 'lucide-react';
import { Elapsed } from '@/components/activity/Elapsed';
import { agentTitle, isRunning } from '@/threads/panels/agents/agentsState';
import { useAgents } from '@/threads/panels/agents/AgentsContext';
import { PreviewCard } from '@/threads/panels/preview/PreviewStateCard';
import type { PageProps } from '@/types/shared';
import type { ThreadPageData } from '@/types/threads';
import { TryAgainButton } from './TryAgainButton';

/** The place of the picture while an idea has none: being made, not made, or not asked for yet. */
export function FirstPicture() {
    const { composer, runs, steps, stopped, canDrive } = usePage<PageProps<ThreadPageData>>().props;
    const agent = useAgents()?.rows.find(isRunning);

    if (composer.state === 'working') {
        const now = steps.find((step) => step.state === 'active')?.title ?? (agent === undefined ? null : agentTitle(agent));
        const since = runs.find((run) => run.isActive)?.startedAt ?? null;

        return (
            <PreviewCard testId="idea-first-picture" icon={<Loader2 size={17} className="animate-spin motion-reduce:animate-none" aria-hidden />} title="Yak makes the first picture" subtitle="It shows here when it is there. You can write meanwhile.">
                {(now !== null || since !== null) && (
                    <p className="flex min-w-0 items-center gap-2 text-[13px] text-muted">
                        <span className="min-w-0 flex-1 truncate" data-testid="idea-first-picture-now">{now === null ? 'Working' : `Now: ${now}`}</span>
                        <Elapsed since={since} className="tnum shrink-0" />
                    </p>
                )}
            </PreviewCard>
        );
    }

    if (stopped !== null) {
        return (
            <PreviewCard testId="idea-first-picture-failed" icon={<TriangleAlert size={17} aria-hidden />} title="There is no picture yet" subtitle={stopped.summary}>
                {canDrive && <div className="empty:hidden"><TryAgainButton /></div>}
            </PreviewCard>
        );
    }

    return <PreviewCard testId="idea-no-picture" icon={<Lightbulb size={17} aria-hidden />} title="No picture yet" subtitle={composer.state === 'idle' ? 'Say what you want to see, and Yak draws it here.' : 'Yak made no page for this idea.'} />;
}
