import { cn } from '@geocodio/console-ui';
import { usePage } from '@inertiajs/react';
import { rebuildProgress } from '@/threads/threadStatus';
import { ownerLabel } from '@/components/threads/teleport/ownerLabel';
import type { PanelProps } from '@/threads/panels';
import type { ThreadEnvironment } from '@/types/thread-changes';
import type { ThreadPageData } from '@/types/threads';
import { OverviewGroup } from './OverviewRow';
import { StatusCard } from './StatusCard';

type SandboxState = ThreadEnvironment['sandbox']['state'];

const DOT: Record<SandboxState, string> = {
    running: 'bg-ok',
    starting: 'bg-info',
    paused: 'bg-warn',
    stopped: 'bg-idle',
    destroying: 'bg-idle',
    destroyed: 'bg-idle',
    none: 'bg-idle',
};

const LABEL: Record<SandboxState, string> = {
    running: 'Running',
    starting: 'Starting',
    paused: 'Paused',
    stopped: 'Stopped',
    destroying: 'Being removed',
    destroyed: 'Removed',
    none: 'No sandbox yet',
};

function sandboxSentence(state: SandboxState, stoppedAfterMinutes: number, isWorking: boolean): string {
    switch (state) {
        case 'running':
            return isWorking ? `Yak is working in it now. Sleeps after ${stoppedAfterMinutes} idle minutes.` : 'The sandbox is awake and ready.';
        case 'starting':
            return 'The sandbox is starting.';
        case 'paused':
            return `Wakes in about a second when you send a message. Stops on its own after ${stoppedAfterMinutes} idle minutes.`;
        case 'stopped':
            return 'The sandbox is stopped. Sending a message rebuilds it from the thread history.';
        case 'destroying':
            return 'The sandbox is being removed.';
        case 'destroyed':
            return 'The sandbox was removed. Sending a message rebuilds it from the thread history.';
        case 'none':
            return 'A sandbox is created when you send the first message.';
    }
}


/** The state of the sandbox and what it means for the next message. */
export function SandboxState({ composerState, environment }: Pick<PanelProps, 'composerState'> & { environment: ThreadEnvironment }) {
    const { teleport } = usePage<ThreadPageData & Record<string, unknown>>().props;

    if (composerState === 'disabled_computer') {
        const place = teleport.viewerIsOwner ? 'your computer' : ownerLabel(teleport);

        return (
            <div data-testid="environment-sandbox-state">
                <div className="flex items-center gap-2 text-[13px] font-medium text-body">
                    <span className="inline-block size-1.5 rounded-pill bg-idle" aria-hidden />
                    On {place}
                </div>
                <p className="mt-0.5 text-[12px] text-muted">This thread is on {place}, so the Yak sandbox is not running it.</p>
            </div>
        );
    }

    return (
        <div data-testid="environment-sandbox-state">
            <div className="flex items-center gap-2 text-[13px] font-medium text-body">
                <span className={cn('inline-block size-1.5 rounded-pill', DOT[environment.sandbox.state])} aria-hidden />
                Sandbox {LABEL[environment.sandbox.state].toLowerCase()}
            </div>
            <p className="mt-0.5 text-[12px] text-muted">{sandboxSentence(environment.sandbox.state, environment.stoppedAfterMinutes, composerState === 'working')}</p>
        </div>
    );
}

/** The first environment group: the rebuild or waiting card, shown only when there is something to say. */
export function StatusGroup({ thread, notice, composerState, environmentSwitch = null }: PanelProps) {
    const hasCard = (notice !== null && notice !== undefined && rebuildProgress(notice) !== null) || notice?.kind === 'waiting_for_account' || notice?.kind === 'server_unreachable';

    if (!hasCard && environmentSwitch?.to !== 'Yak') {
        return null;
    }

    return (
        <OverviewGroup>
            <div className="flex flex-col gap-3">
                <StatusCard thread={thread} notice={notice} composerState={composerState} />
                {environmentSwitch?.to === 'Yak' && (
                    <p className="text-[12px] text-muted" data-testid="environment-built-note">
                        Built today at {new Date(environmentSwitch.at).toLocaleTimeString(undefined, { timeStyle: 'short' })} from {environmentSwitch.from}. See the note.
                    </p>
                )}
            </div>
        </OverviewGroup>
    );
}
