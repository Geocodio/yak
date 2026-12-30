import { Info, Sparkles } from 'lucide-react';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import type { ThreadQueue } from '@/types/threads';

/** Who Yak works for while others wait, and whose Claude account the thread runs on. */
export function QueueStatus({ queue }: { queue: ThreadQueue | null }) {
    const working = queue === null || queue.pause !== null || !queue.workingFor?.person ? null : { person: queue.workingFor.person, text: queue.workingFor.text };

    if (working === null && !queue?.accountNote) {
        return null;
    }

    return (
        <div className="flex flex-col divide-y divide-hair rounded-t-card border-b border-hair bg-panel-2 max-lg:basis-full in-data-[slim=true]:basis-full">
            {working !== null && (
                <div className="flex min-h-[30px] min-w-0 items-center gap-2 py-1 pr-1.5 pl-2.5 text-[12.5px]" data-testid="thread-queue-working">
                    <span className="inline-flex h-5 shrink-0 items-center gap-1 rounded-pill bg-info-soft px-2 text-[11px] font-medium text-info">
                        <Sparkles size={11} aria-hidden="true" />
                        Working for
                    </span>
                    <PersonAvatar name={working.person.name} avatarUrl={working.person.avatarUrl} size={18} colour={working.person.colour} initials={working.person.initials} />
                    <span className="shrink-0 font-medium text-body">{working.person.firstName}</span>
                    <span className="min-w-0 flex-1 truncate text-body" title={working.text}>
                        {working.text.split('\n')[0]}
                        {queue?.hasAgentsRunning && <span className="text-faint"> · agents still running</span>}
                    </span>
                </div>
            )}
            {queue?.accountNote && (
                <div className="flex min-h-[26px] items-center gap-1.5 py-1 pr-2 pl-2.5 text-[11.5px] text-faint" data-testid="thread-queue-account">
                    <Info size={12} aria-hidden="true" className="shrink-0" />
                    <span>{queue.accountNote}</span>
                </div>
            )}
        </div>
    );
}
