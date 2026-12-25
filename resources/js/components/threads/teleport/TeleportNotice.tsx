import { Link, router } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { Hourglass, Laptop, Terminal, TriangleAlert } from 'lucide-react';
import { timeAgo } from '@/components/settings/ssh/KeyRow';
import { StopNowButton } from '@/components/threads/teleport/StopNowButton';
import { formatTime } from '@/components/shell/formatTime';
import { destroy } from '@/routes/threads/teleport-request';
import { show } from '@/routes/threads';
import type { TeleportData, ThreadData } from '@/types/threads';

function Banner({ tone, icon, title, children, actions }: { tone: 'info' | 'warning'; icon?: React.ReactNode; title?: string; children: React.ReactNode; actions?: React.ReactNode }) {
    return (
        <div
            className={`flex flex-wrap items-center justify-between gap-3 rounded-lg px-4 py-3 text-[13px] ${tone === 'warning' ? 'bg-warn-soft' : 'bg-accent-soft'}`}
            data-testid="teleport-notice"
        >
            <div className="flex min-w-0 flex-1 items-start gap-3">
                {icon && <span className="mt-0.5 shrink-0">{icon}</span>}
                <div className="min-w-0">
                    {title && <p className="font-medium text-body">{title}</p>}
                    <div className={title ? 'mt-0.5 text-muted' : ''}>{children}</div>
                </div>
            </div>
            {actions && <div className="flex items-center gap-2">{actions}</div>}
        </div>
    );
}

/** The way back to the thread that this one goes on from. */
export function ContinuedFromNotice({ teleport }: { teleport: TeleportData }) {
    if (teleport.continuedFromThreadId === null) {
        return null;
    }

    return (
        <Banner tone="info">
            <Link href={show.url(teleport.continuedFromThreadId)} className="text-accent-text hover:underline" data-testid="teleport-continued-from">
                Continued from {teleport.continuedFromTitle ?? `thread ${teleport.continuedFromThreadId}`}
            </Link>
        </Banner>
    );
}

/** What a teleport to a computer waits for, or why it failed, above the message box. Once a computer has the thread, TeleportCard takes over. */
export function TeleportNotice({
    thread,
    teleport,
    onShowCommand,
}: {
    thread: ThreadData;
    teleport: TeleportData;
    onShowCommand: () => void;
}) {
    const since = formatTime(teleport.since);
    const cancel = () => router.delete(destroy.url(thread.id), { preserveScroll: true });
    if (teleport.state === 'waiting') {
        return (
            <Banner
                tone="info"
                icon={<Hourglass size={16} />}
                title="Waiting for a computer"
                actions={
                    <>
                        <Button variant="primary" icon={<Terminal size={14} />} onClick={onShowCommand} data-testid="teleport-show-command">Show command</Button>
                        <Button variant="tertiary" onClick={cancel}>Cancel teleport</Button>
                    </>
                }
            >
                Run <code className="font-mono">{teleport.command}</code> in your checkout of {thread.repo}. Yak keeps the thread until then. Messages you send now are included when it moves.
            </Banner>
        );
    }

    if (teleport.state === 'teleporting' && !teleport.runningTurn) {
        return (
            <Banner tone="info" icon={<Laptop size={16} />} title="On its way to a computer" actions={<Button variant="tertiary" onClick={cancel}>Cancel teleport</Button>}>
                Yak pushes the work and hands over the conversation. The thread moves on its own after that.
            </Banner>
        );
    }

    if (teleport.state === 'teleporting') {
        return (
            <Banner
                tone="warning"
                icon={<Laptop size={16} />}
                title={`${teleport.ownerDevice?.name ?? 'A computer'} is waiting for this turn to finish`}
                actions={
                    <>
                        <StopNowButton threadId={thread.id} testId="teleport-stop-now" />
                        <Button variant="tertiary" onClick={cancel}>Cancel teleport</Button>
                    </>
                }
            >
                You ran <code className="font-mono">{teleport.command}</code>. Yak is finishing its turn, started {since ? timeAgo(teleport.since as string) : 'a moment ago'}, and the thread moves on its own after that. Stopping now keeps the work done so far.
            </Banner>
        );
    }

    if (teleport.state === 'none' && teleport.failure !== null) {
        return (
            <Banner tone="warning" icon={<TriangleAlert size={16} className="text-warn" />} title="Teleport failed" actions={<Button variant="secondary" onClick={onShowCommand} data-testid="teleport-try-again">Try again</Button>}>
                {teleport.failure.message} The thread is still on Yak.
            </Banner>
        );
    }

    return null;
}
