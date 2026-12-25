import { Button } from '@geocodio/console-ui';
import { useState } from 'react';
import { useDocsUrl } from '@/lib/docsUrl';
import { CommandBlock } from '@/components/threads/teleport/CommandBlock';
import { ownerLabel } from '@/components/threads/teleport/ownerLabel';
import { TeleportFailure, TeleportLiveLine } from '@/components/threads/teleport/TeleportStatus';
import type { TeleportData, ThreadData } from '@/types/threads';

/** What the teleport dialog shows for a thread on a computer. The command runs inside Claude Code there. */
export function TeleportToYak({ thread, teleport, onClose }: { thread: ThreadData; teleport: TeleportData; onClose: () => void }) {
    const teleportDocs = useDocsUrl('teleport/');
    const [sendHeld, setSendHeld] = useState(true);
    const hasHeld = teleport.heldEvents.length > 0;
    const device = ownerLabel(teleport);

    return (
        <div className="flex flex-col gap-4 p-5 text-[13px]">
            <TeleportFailure teleport={teleport} />

            <div className="flex flex-col gap-1.5">
                <p className="font-medium">In the Claude Code session on {device}</p>
                <CommandBlock command="/yak:yak teleport" testId="teleport-command" prefix="" />
                <p className="text-[12px] text-muted">The thread waits on Yak for your next message.</p>
            </div>

            <div className="flex flex-col gap-1.5">
                <p className="font-medium">To start a turn right away</p>
                <CommandBlock command={'/yak:yak teleport "Fix the lint failure on the PR"'} testId="teleport-command-with-message" prefix="" />
            </div>

            {hasHeld && (
                <label className="flex items-start gap-2">
                    <input type="checkbox" checked={sendHeld} onChange={(event) => setSendHeld(event.target.checked)} />
                    <span>Send the held events to Yak as the first message ({teleport.heldEvents.length} waiting)</span>
                </label>
            )}

            <p className="rounded-lg bg-panel-2 p-3 text-[12.5px] leading-relaxed text-muted">
                The command commits any uncommitted files as one WIP commit without asking (it lists them), pushes <code className="font-mono text-[11.5px]">{thread.branch}</code> and uploads the conversation. After that the session on {device} becomes read-only.{' '}
                <a href={teleportDocs} target="_blank" rel="noreferrer" className="text-accent-text hover:underline">
                    How teleport works
                </a>
            </p>

            <TeleportLiveLine>Waiting for {device}. This closes when the thread is back.</TeleportLiveLine>

            <div className="flex justify-end">
                <Button variant="primary" onClick={onClose} data-testid="teleport-done">
                    Done
                </Button>
            </div>
        </div>
    );
}
