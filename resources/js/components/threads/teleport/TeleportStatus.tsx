import { TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import type { TeleportData } from '@/types/threads';

/** What the open dialog waits for. */
export function TeleportLiveLine({ children }: { children: ReactNode }) {
    return (
        <p className="flex items-center gap-2.5 rounded-lg bg-panel-2 px-3 py-2.5 text-[12.5px] text-body" role="status" data-testid="teleport-live-line">
            <span className="size-2 shrink-0 animate-pulse rounded-full bg-info motion-reduce:animate-none" aria-hidden="true" />
            <span>{children}</span>
        </p>
    );
}

/** Why the last teleport did not move the thread; it is still where it was. */
export function TeleportFailure({ teleport }: { teleport: TeleportData }) {
    if (teleport.failure === null) {
        return null;
    }

    return (
        <p className="flex items-start gap-2 rounded-lg bg-warn-soft px-3 py-2.5 text-[12.5px] text-body" role="alert" data-testid="teleport-failure">
            <TriangleAlert size={14} className="mt-0.5 shrink-0 text-warn" aria-hidden="true" />
            <span><strong className="font-medium">The last teleport failed.</strong> {teleport.failure.message}</span>
        </p>
    );
}
