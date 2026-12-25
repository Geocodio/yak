import { Dialog } from '@geocodio/console-ui';
import { Cloud, Laptop } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { TeleportToComputer } from '@/components/threads/teleport/TeleportToComputer';
import { TeleportToYak } from '@/components/threads/teleport/TeleportToYak';
import { ownerLabel } from '@/components/threads/teleport/ownerLabel';
import type { TeleportData, ThreadData } from '@/types/threads';

/** Long enough to read the two short lines; the page behind says the same. */
const CLOSES_AFTER_MS = 2500;

function Place({ isArrival = false, children }: { isArrival?: boolean; children: ReactNode }) {
    return <span className={`grid size-12 place-items-center rounded-[10px] ${isArrival ? 'bg-ok-soft text-ok' : 'bg-panel-2 text-muted'}`}>{children}</span>;
}

function Arrived({ teleport }: { teleport: TeleportData }) {
    const isOnDevice = teleport.state === 'on_device';
    const [From, To] = isOnDevice ? [Cloud, Laptop] : [Laptop, Cloud];

    return (
        <div className="relative flex flex-col items-center gap-1.5 px-6 pt-8 pb-9 text-center" data-testid="teleport-arrived">
            <div className="mb-2 flex items-center gap-2.5" aria-hidden="true">
                <Place><From size={22} /></Place>
                <span className="h-0.5 w-16 overflow-hidden rounded-pill bg-hair-strong"><span className="teleport-trip block h-full bg-ok" /></span>
                <Place isArrival><To size={22} /></Place>
            </div>
            <p className="text-[15px] font-semibold text-body">{isOnDevice ? `Teleported to ${ownerLabel(teleport)}` : 'Back on Yak'}</p>
            <p className="text-[13px] text-muted">{!isOnDevice ? 'Yak has the thread and its work.' : teleport.viewerIsOwner ? 'Keep going in Claude Code there.' : 'The thread is on that computer now.'}</p>
        </div>
    );
}

/**
 * Teleport in the direction the thread could go when the dialog opened. It follows the move: once the thread is on the
 * other side, the dialog says so and closes itself, in place of offering the way back.
 */
export function TeleportDialog({ thread, teleport, open, onOpenChange }: { thread: ThreadData; teleport: TeleportData; open: boolean; /** Stable, such as a state setter: the closing timer starts again when it changes. */ onOpenChange: (open: boolean) => void }) {
    const isOnDevice = teleport.state === 'on_device';
    const [wasOpen, setWasOpen] = useState(open);
    const [startedOnDevice, setStartedOnDevice] = useState(isOnDevice);

    if (open !== wasOpen) {
        setWasOpen(open);

        // Closing keeps the side it opened on, so the text does not change while the dialog fades.
        if (open) {
            setStartedOnDevice(isOnDevice);
        }
    }

    const hasArrived = startedOnDevice !== isOnDevice;

    useEffect(() => {
        if (!open || !hasArrived) {
            return;
        }
        const timer = window.setTimeout(() => onOpenChange(false), CLOSES_AFTER_MS);

        return () => window.clearTimeout(timer);
    }, [open, hasArrived, onOpenChange]);

    const close = () => onOpenChange(false);

    return (
        <Dialog
            open={open}
            onOpenChange={onOpenChange}
            title={startedOnDevice ? 'Teleport to Yak' : 'Teleport to computer'}
            hideTitle={hasArrived}
            description={hasArrived ? undefined : startedOnDevice ? `Bring this thread back from the Claude Code session on ${ownerLabel(teleport)}.` : 'Continue this thread in Claude Code on one of your computers. Only committed work travels, through GitHub.'}
            width="w-[min(560px,100vw)]"
            data-testid="teleport-dialog"
        >
            {/* Always in the page, so a screen reader hears the change. */}
            <div role="status">{hasArrived && <Arrived teleport={teleport} />}</div>
            {!hasArrived && (startedOnDevice ? <TeleportToYak thread={thread} teleport={teleport} onClose={close} /> : <TeleportToComputer thread={thread} teleport={teleport} onClose={close} />)}
        </Dialog>
    );
}
