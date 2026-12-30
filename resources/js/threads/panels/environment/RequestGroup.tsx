import { Skeleton } from '@geocodio/console-ui';
import { useContentEntrance } from '@/lib/useContentEntrance';
import type { PanelProps } from '@/threads/panels';
import { OverviewGroup, OverviewList, OverviewRow } from './OverviewRow';

/** Whose request runs or who stopped it, and who is responsible. The header says the state itself, so this is hidden when it has no name to add. */
export function RequestGroup({ request, runs = [] }: PanelProps) {
    const entrance = useContentEntrance(request === undefined);

    if (request === undefined) {
        return (
            <OverviewGroup title="Now" testId="overview-request-loading">
                <div className="flex flex-col gap-3">
                    <Skeleton className="h-4 w-2/3" />
                    <Skeleton className="h-4 w-1/2" />
                </div>
            </OverviewGroup>
        );
    }

    const { responsibleName, status } = request;
    const latestRun = runs.at(-1);
    const person = !latestRun?.showsAttribution ? null : status.key === 'working' && latestRun.isActive && latestRun.requester ? `for ${latestRun.requester.firstName}` : status.key === 'stopped' && latestRun.isLatestRun && latestRun.stoppedBy ? `by ${latestRun.stoppedBy.firstName}` : null;

    if (person === null && responsibleName === null) {
        return null;
    }

    return (
        <OverviewGroup title="Now" testId="overview-request">
            <OverviewList className={entrance}>
                {person !== null && (
                    <OverviewRow label="Status" testId="request-status">
                        <span>
                            {status.label} <span className="text-muted" data-testid="request-status-person">· {person}</span>
                        </span>
                    </OverviewRow>
                )}
                {responsibleName !== null && (
                    <OverviewRow label="Responsible" testId="request-responsible">
                        {responsibleName}
                    </OverviewRow>
                )}
            </OverviewList>
        </OverviewGroup>
    );
}
