import { useNow } from '@/components/activity/Elapsed';
import { WorkingBar } from './WorkingBar';
import { savingWait } from './saving';

/** The row on top of the composer between the end of a turn and the push of its changes. A closed composer shows only the warning. */
export function SavingBar({ since, isCollapsed }: { since: string; isCollapsed: boolean }) {
    const { isSlow, waited } = savingWait(since, useNow());

    if (!isSlow) {
        return isCollapsed ? null : <WorkingBar label="Saving the changes" since={since} />;
    }

    return (
        <div className="flex items-center gap-2.5 border-b border-hair bg-warn-soft px-3.5 py-2 text-[13px] text-muted max-lg:basis-full" data-testid="thread-saving-slow-bar">
            <span className="activity-pulse size-2 shrink-0 rounded-full bg-warn" aria-hidden />
            <span>
                <span className="font-semibold text-body">Changes not saved yet</span> · <span className="tnum">{waited}</span> · Yak is busy, they are safe in the sandbox
            </span>
        </div>
    );
}
