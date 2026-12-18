import { Popover } from '@base-ui/react/popover';
import { PublicRepoBadge } from '@/components/repositories/PublicRepoBadge';
import { PublicRepoLimits } from '@/threads/panels/environment/PublicRepoLimits';
import { usePublicRepoLimits } from '@/threads/usePublicRepoLimits';

/** The Public repo badge of a thread header; hovering, tapping or clicking it shows what Yak can use and what is off. Nothing for a thread outside a public repo. */
export function PublicRepoHeaderBadge() {
    const limits = usePublicRepoLimits();

    if (limits === undefined) {
        return null;
    }

    return (
        <Popover.Root>
            <Popover.Trigger openOnHover delay={200} closeDelay={200} className="inline-flex shrink-0 cursor-default rounded-pill outline-none focus-visible:ring-2 focus-visible:ring-accent" data-testid="public-repo-trigger">
                <PublicRepoBadge />
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Positioner side="bottom" align="start" sideOffset={6} className="z-50 outline-none">
                    <Popover.Popup className="ui-floating w-80 max-w-[calc(100vw-24px)] rounded-[10px] border border-hair-strong bg-panel p-4 text-body whitespace-normal shadow-overlay outline-none" data-testid="public-repo-tooltip">
                        <Popover.Title className="sr-only">Public repo</Popover.Title>
                        <PublicRepoLimits limits={limits} />
                    </Popover.Popup>
                </Popover.Positioner>
            </Popover.Portal>
        </Popover.Root>
    );
}
