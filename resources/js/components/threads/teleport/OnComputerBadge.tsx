import { Laptop } from 'lucide-react';
import { ownerLabel } from '@/components/threads/teleport/ownerLabel';
import type { TeleportData } from '@/types/threads';

/** Beside the title while a computer has the thread. */
export function OnComputerBadge({ teleport }: { teleport: TeleportData }) {
    if (teleport.state !== 'on_device') {
        return null;
    }

    return (
        <span data-testid="on-computer-badge" title={`On ${ownerLabel(teleport)}`} className="inline-flex max-w-[45%] shrink-0 items-center gap-1 rounded-pill bg-brand-soft px-2 py-0.5 text-[11px] font-medium text-brand">
            <Laptop size={11} className="shrink-0" aria-hidden="true" />
            <span className="truncate">On {ownerLabel(teleport)}</span>
        </span>
    );
}
