import { Unplug } from 'lucide-react';
import { usePublicRepoLimits } from '@/threads/usePublicRepoLimits';

/** One line at the top of the message box while a public repo thread runs this turn without its connections, with why. */
export function ConnectionsOffLine() {
    const off = usePublicRepoLimits()?.connectionsOff ?? null;

    if (off === null) {
        return null;
    }

    return (
        <div className="row-enter flex min-h-[33px] min-w-0 items-center gap-2 rounded-t-[inherit] border-b border-hair bg-panel-2 px-3.5 py-1.5 text-[12.5px] text-muted max-lg:basis-full" data-testid="connections-off-line">
            <Unplug size={14} className="shrink-0" aria-hidden />
            <b className="shrink-0 font-semibold whitespace-nowrap text-body">Connections off this turn</b>
            <span className="min-w-0 truncate" title={off.text} data-testid="connections-off-reason">
                {off.text}
            </span>
        </div>
    );
}
