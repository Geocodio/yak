import { PreviewCard } from '@base-ui/react/preview-card';
import { PublicRepoBadge } from '@/components/repositories/PublicRepoBadge';
import { PublicRepoLimits } from '@/threads/panels/environment/PublicRepoLimits';
import { usePublicRepoLimits } from '@/threads/usePublicRepoLimits';

/** The Public repo badge of a thread header; hovering or focusing it shows what Yak can use and what is off. Nothing for a thread outside a public repo. */
export function PublicRepoHeaderBadge() {
    const limits = usePublicRepoLimits();

    if (limits === undefined) {
        return null;
    }

    return (
        <PreviewCard.Root>
            <PreviewCard.Trigger delay={200} render={<span tabIndex={0} className="inline-flex shrink-0 cursor-default rounded-pill outline-none focus-visible:ring-2 focus-visible:ring-accent" />}>
                <PublicRepoBadge />
            </PreviewCard.Trigger>
            <PreviewCard.Portal>
                <PreviewCard.Positioner side="bottom" align="start" sideOffset={6} className="z-50 outline-none">
                    <PreviewCard.Popup className="ui-floating w-80 max-w-[calc(100vw-24px)] rounded-[10px] border border-hair-strong bg-panel p-4 text-body whitespace-normal shadow-overlay outline-none" data-testid="public-repo-tooltip">
                        <PublicRepoLimits limits={limits} />
                    </PreviewCard.Popup>
                </PreviewCard.Positioner>
            </PreviewCard.Portal>
        </PreviewCard.Root>
    );
}
