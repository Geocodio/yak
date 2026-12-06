import type { Spot } from './liveLayer';
import { useReportSpot } from './useLiveLayer';

/** Says where this person is while it is mounted; render it only where one view of the thread reports. */
export function ReportSpot({ spot }: { spot: Spot | null }) {
    useReportSpot(spot);

    return null;
}
