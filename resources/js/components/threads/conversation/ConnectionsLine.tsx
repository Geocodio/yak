import { router } from '@inertiajs/react';
import { Button, ConfirmDialog, toast } from '@geocodio/console-ui';
import { Plug, Unplug } from 'lucide-react';
import { useState } from 'react';
import { destroy, store } from '@/routes/threads/connections';
import { usePublicRepoLimits } from '@/threads/usePublicRepoLimits';

/**
 * One line at the top of the message box of a public repo thread: that connections are off this turn, with why, or who turned
 * them on. A thread that was started from outside has a button here to turn them on or off.
 */
export function ConnectionsLine({ threadId }: { threadId: string }) {
    const limits = usePublicRepoLimits();
    const [isAsking, setIsAsking] = useState(false);
    const [isSending, setIsSending] = useState(false);
    const off = limits?.connectionsOff ?? null;
    const control = limits?.connectionsSwitch ?? null;
    const turnedOnBy = control?.turnedOnBy ?? null;

    if (limits === undefined || (off === null && turnedOnBy === null)) {
        return null;
    }

    const isOn = turnedOnBy !== null && (off === null || control?.isFromNextTurn === true);
    const Icon = isOn || off?.isSentryOn ? Plug : Unplug;
    const title = isOn ? (control?.isFromNextTurn ? 'Connections on from the next turn' : 'Connections on') : off?.isSentryOn ? 'Only Sentry is on' : control !== null && turnedOnBy === null ? 'Connections off' : 'Connections off this turn';
    const reason = isOn ? `Turned on by ${turnedOnBy}` : (off?.text ?? '');
    const names = new Intl.ListFormat('en').format([...limits.activeConnections, ...(limits.hasHiddenConnections ? ['connections that only other people may use'] : [])]) || 'every active connection';

    const send = (method: 'post' | 'delete') =>
        router.visit(method === 'post' ? store.url(threadId) : destroy.url(threadId), {
            method,
            preserveScroll: true,
            preserveState: true,
            onStart: () => setIsSending(true),
            onError: () => toast.error('Could not change the connections. Try again.'),
            onFinish: () => {
                setIsSending(false);
                setIsAsking(false);
            },
        });

    // The composer opens its tools row when something inside it takes focus; on a phone that moves this line between the
    // press and the release of a tap, so focus here stays here.
    return (
        <div onFocus={(event) => event.stopPropagation()} className="row-enter flex min-h-[33px] min-w-0 items-center gap-2 border-b border-hair bg-panel-2 px-3.5 py-1.5 text-[12.5px] text-muted" data-testid="connections-line">
            <Icon size={14} className="shrink-0" aria-hidden />
            <b className="shrink-0 font-semibold whitespace-nowrap text-body">{title}</b>
            <span className="min-w-0 flex-1 truncate" title={reason} data-testid="connections-reason">
                {reason}
            </span>
            {control?.canPress && (
                <Button variant="link" className="max-lg:-my-1.5 max-lg:min-h-11" pending={isSending} onClick={() => (turnedOnBy === null ? setIsAsking(true) : send('delete'))} data-testid="connections-switch">
                    {turnedOnBy !== null ? 'Turn off' : off?.isSentryOn ? 'Turn on all' : 'Turn on'}
                </Button>
            )}
            <ConfirmDialog
                open={isAsking}
                onOpenChange={setIsAsking}
                title="Turn on connections in this thread?"
                body={
                    <>
                        <p>
                            Yak can use <b className="font-semibold text-body">{names}</b> when a person with write access sends a message.
                        </p>
                        <p className="mt-2.5">This thread started outside Yak, so a stranger may have written some of its text. Yak could be tricked into using what it reads here, and the pull request is public.</p>
                    </>
                }
                confirmLabel="Turn on"
                destructive={false}
                busy={isSending}
                onConfirm={() => send('post')}
                confirmTestId="connections-turn-on"
            />
        </div>
    );
}
