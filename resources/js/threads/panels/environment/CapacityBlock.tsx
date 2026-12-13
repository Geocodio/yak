import { CapacityMeter } from '@/components/threads/conversation/CapacityMeter';
import type { ThreadCapacity } from '@/types/threads';
import { OverviewGroup } from './OverviewRow';

/** The three limits a waiting or working thread can hit; renders nothing without capacity values. */
export function CapacityBlock({ capacity, accountName }: { capacity: ThreadCapacity | null; accountName: string | null }) {
    if (capacity === null) {
        return null;
    }

    const isFull = (limit: { used: number; limit: number }) => limit.used >= limit.limit;

    return (
        <OverviewGroup title="Capacity" testId="capacity-block">
            <div className="flex flex-col gap-3">
                <CapacityMeter label={`Turns on ${accountName ?? 'the account'}`} used={capacity.turns.used} limit={capacity.turns.limit} blocking={isFull(capacity.turns)} />
                <CapacityMeter label="Awake sandboxes" used={capacity.sandboxes.used} limit={capacity.sandboxes.limit} blocking={isFull(capacity.sandboxes)} />
                <CapacityMeter label="Your share" used={capacity.share.used} limit={capacity.share.limit} blocking={isFull(capacity.share)} />
            </div>
        </OverviewGroup>
    );
}
