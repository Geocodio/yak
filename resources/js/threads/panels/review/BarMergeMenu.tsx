import { Popover } from '@base-ui/react/popover';
import { Skeleton } from '@geocodio/console-ui';
import { useRef, type ComponentProps, type ReactNode } from 'react';
import { SmoothHeight } from '@/components/SmoothHeight';
import { PullRequestsDetails } from '@/components/threads/header/PullRequestsButton';
import { usePullRequestFlow } from '@/components/threads/header/merge/PullRequestFlow';
import { ActionButton, Spinner } from '@/components/threads/header/merge/ui';
import { BAR_MENU } from '@/components/threads/header/pullRequestFamily';
import { PullRequestDetails } from '@/threads/panels/changes/OpenPullRequestButton';

type Props = {
    children: ReactNode;
    /** Every pull request of the family; null when there is only one. */
    family: Omit<ComponentProps<typeof PullRequestsDetails>, 'Title'> | null;
    only: Omit<ComponentProps<typeof PullRequestDetails>, 'children'> | null;
};

/** The merge menu of the header, over the review bar: for "Merge all", and for every Merge on a page whose header has no menu. */
export function BarMergeMenu({ children, family, only }: Props) {
    const flow = usePullRequestFlow();
    const anchor = useRef<HTMLDivElement>(null);
    const popup = useRef<HTMLDivElement>(null);

    return (
        <div ref={anchor}>
            {children}
            <Popover.Root open={flow.openMenu === BAR_MENU} onOpenChange={(open) => flow.setOpenMenu(open ? BAR_MENU : null)}>
                <Popover.Portal>
                    <Popover.Positioner anchor={anchor} side="top" align="end" sideOffset={6} className="z-50 outline-none">
                        <Popover.Popup ref={popup} initialFocus={popup} className="ui-floating max-h-[var(--available-height)] w-[26rem] max-w-[calc(100vw-24px)] overflow-y-auto rounded-[10px] border border-hair-strong bg-panel text-[13px] text-body shadow-overlay outline-none" data-testid="bar-merge-menu">
                            <SmoothHeight>
                                {family !== null && flow.data !== null ? (
                                    <PullRequestsDetails {...family} Title={Popover.Title} />
                                ) : family !== null ? (
                                    <>
                                        <Popover.Title className="m-0 px-3.5 pt-3 pb-2 text-[13px] font-semibold">{family.pullRequests.length} pull requests</Popover.Title>
                                        {flow.error !== null ? (
                                            <div className="flex min-h-11 items-center gap-2 px-3.5 pb-3 text-[12.5px] text-muted" role="alert">
                                                <span className="flex-1">The details could not be loaded.</span>
                                                <ActionButton size="sm" disabled={flow.isLoading} onClick={flow.reload} data-testid="bar-merge-menu-retry">
                                                    {flow.isLoading && <Spinner size={12} />}
                                                    {flow.isLoading ? 'Trying again…' : 'Try again'}
                                                </ActionButton>
                                            </div>
                                        ) : (
                                            <div className="flex flex-col gap-4 px-3.5 pt-1 pb-4" role="status" aria-label="Loading the pull requests" data-testid="bar-merge-menu-loading">
                                                {family.pullRequests.map(({ url }) => <Skeleton key={url} className="h-4 w-full" />)}
                                            </div>
                                        )}
                                    </>
                                ) : (
                                    only !== null && (
                                        <>
                                            <Popover.Title className="sr-only">Pull request #{only.pullRequest.number}</Popover.Title>
                                            <PullRequestDetails {...only} />
                                        </>
                                    )
                                )}
                            </SmoothHeight>
                        </Popover.Popup>
                    </Popover.Positioner>
                </Popover.Portal>
            </Popover.Root>
        </div>
    );
}
