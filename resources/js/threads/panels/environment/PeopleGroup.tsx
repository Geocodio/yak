import { VisibilityRow } from '@/components/threads/share/VisibilityRow';
import type { PanelProps } from '@/threads/panels';
import { OverviewGroup } from './OverviewRow';

/** Who can work in the thread, for the person who may change it. */
export function PeopleGroup({ thread }: PanelProps) {
    return thread.canShare ? (
        <OverviewGroup title="People" testId="overview-people">
            <VisibilityRow thread={thread} />
        </OverviewGroup>
    ) : null;
}
