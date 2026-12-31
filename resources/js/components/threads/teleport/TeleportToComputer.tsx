import { router, usePage } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { Terminal, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { TeleportSetup } from '@/components/teleport/TeleportSetup';
import { CommandBlock } from '@/components/threads/teleport/CommandBlock';
import { TeleportProjectFiles } from '@/components/projects/thread/TeleportProjectFiles';
import { StopNowButton } from '@/components/threads/teleport/StopNowButton';
import { TeleportFailure, TeleportLiveLine } from '@/components/threads/teleport/TeleportStatus';
import { useDocsUrl } from '@/lib/docsUrl';
import { destroy, store } from '@/routes/threads/teleport-request';
import type { SharedProps } from '@/types/shared';
import type { TeleportData, ThreadData } from '@/types/threads';

const docsLinkClass = 'text-accent-text hover:underline';

/**
 * What the teleport dialog shows for a thread that Yak owns: the command, then the move once the command runs. Pressing
 * Done marks the thread as waiting; nothing changes until the command runs.
 */
export function TeleportToComputer({ thread, teleport, onClose }: { thread: ThreadData; teleport: TeleportData; onClose: () => void }) {
    const [runningTurn, setRunningTurn] = useState<'wait' | 'stop'>('wait');
    const [processing, setProcessing] = useState(false);
    const { publishWarning, setup } = usePage<{ publishWarning: boolean } & SharedProps>().props;
    const teleportDocs = useDocsUrl('teleport/');
    const installDocs = useDocsUrl('teleport/#install');
    const needsSetup = !teleport.hasDevices && !(setup?.hasDevice ?? false);

    const done = () => {
        if (teleport.state === 'waiting') {
            onClose();
            return;
        }
        router.post(
            store.url(thread.id),
            { ...(teleport.runningTurn ? { running_turn: runningTurn } : {}), ...(publishWarning ? { acknowledged_private_publish: true } : {}) },
            { preserveScroll: true, onStart: () => setProcessing(true), onFinish: () => setProcessing(false), onSuccess: onClose },
        );
    };

    const cancel = () => {
        if (teleport.state === 'waiting' || teleport.state === 'teleporting') {
            router.delete(destroy.url(thread.id), { preserveScroll: true, onSuccess: onClose });
            return;
        }
        onClose();
    };

    if (teleport.state === 'teleporting') {
        return (
            <div className="flex flex-col gap-4 p-5 text-[13px]" data-testid="teleport-moving">
                <TeleportLiveLine>
                    {teleport.runningTurn ? (
                        <>
                            <strong className="block font-medium">Your computer is connected. Yak finishes its turn first.</strong>
                            <span className="text-muted">The thread moves on its own after that. You can close this.</span>
                        </>
                    ) : (
                        'Your computer is connected. The thread is on its way.'
                    )}
                </TeleportLiveLine>
                <div className="flex flex-wrap justify-end gap-2">
                    <Button variant="tertiary" onClick={cancel} data-testid="teleport-cancel">
                        Cancel teleport
                    </Button>
                    {teleport.runningTurn && <StopNowButton threadId={thread.id} testId="teleport-dialog-stop-now" />}
                </div>
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-4 p-5 text-[13px]">
            <TeleportFailure teleport={teleport} />

            {needsSetup && <TeleportSetup />}

            {!needsSetup && (
                <>
            <div className="flex flex-col gap-1.5">
                <p className="font-medium">
                    In a terminal, inside your checkout of <code className="font-mono text-[12px]">{thread.repo}</code>
                </p>
                <CommandBlock command={teleport.command} testId="teleport-command" />
            </div>

            <div className="flex flex-col gap-1.5">
                <p className="font-medium">Or open it in one click</p>
                <div className="flex flex-wrap items-center gap-2">
                    <a href={teleport.link} className="inline-flex" data-testid="teleport-link">
                        <Button variant="secondary" icon={<Terminal size={13} />} tabIndex={-1}>
                            Open in terminal
                        </Button>
                    </a>
                    <code className="min-w-0 truncate font-mono text-[11.5px] text-muted">{teleport.link}</code>
                </div>
                <p className="text-[12px] leading-relaxed text-muted">
                    Needs the Yak plugin. It asks once where <code className="font-mono text-[11.5px]">{thread.repo}</code> lives on this computer. No plugin yet?{' '}
                    <a href={installDocs} target="_blank" rel="noreferrer" className={docsLinkClass}>
                        Install it
                    </a>
                </p>
            </div>

                </>
            )}

            <TeleportProjectFiles />

            {teleport.runningTurn && (
                <div className="rounded-lg bg-warn-soft p-3 text-[12.5px] leading-relaxed" data-testid="running-note">
                    <div className="flex items-center gap-1.5 font-semibold">
                        <TriangleAlert size={13} className="text-warn" aria-hidden="true" />
                        Yak is in the middle of a turn
                    </div>
                    <p className="mt-1 text-muted">The command asks whether to wait for it to finish (the default) or stop it now. Stopping keeps the work done so far.</p>
                </div>
            )}

            {teleport.runningTurn && (
                <fieldset className="flex flex-col gap-2 rounded-lg bg-warn-soft p-3" data-testid="teleport-running-turn">
                    <legend className="sr-only">Running turn</legend>
                    <label className="flex items-start gap-2">
                        <input type="radio" name="running_turn" checked={runningTurn === 'wait'} onChange={() => setRunningTurn('wait')} />
                        <span>Wait for the turn to finish, then move the thread.</span>
                    </label>
                    <label className="flex items-start gap-2">
                        <input type="radio" name="running_turn" checked={runningTurn === 'stop'} onChange={() => setRunningTurn('stop')} />
                        <span>Stop the turn. Yak saves the work so far, then moves the thread.</span>
                    </label>
                </fieldset>
            )}

            <details className="rounded-lg bg-panel-2 p-3 text-[12.5px] leading-relaxed text-muted">
                <summary className="cursor-pointer font-medium text-body">What happens when you run it</summary>
                <ol className="mt-1.5 list-decimal space-y-0.5 pl-4">
                    <li>
                        Yak commits any unsaved sandbox work as &ldquo;WIP: teleport to local machine&rdquo; and pushes <code className="font-mono text-[11.5px]">{thread.branch}</code>.
                    </li>
                    <li>Your computer fetches and fast-forwards. It never merges or rebases.</li>
                    <li>If your checkout has changes, you choose what happens to them first.</li>
                </ol>
            </details>

            <p className="text-[12px] text-muted">
                Nothing changes until you run the command.{' '}
                <a href={teleportDocs} target="_blank" rel="noreferrer" className={docsLinkClass}>
                    How teleport works
                </a>
            </p>

            {!needsSetup && <TeleportLiveLine>Waiting for your computer. This closes when the thread has moved.</TeleportLiveLine>}

            <div className="flex justify-end gap-2">
                <Button variant="tertiary" onClick={cancel} data-testid="teleport-cancel">
                    Cancel teleport
                </Button>
                <Button variant="primary" pending={processing} disabled={needsSetup} onClick={done} data-testid="teleport-done">
                    Done
                </Button>
            </div>
        </div>
    );
}
