import { usePage } from '@inertiajs/react';
import { CircleSlash, RotateCcw, ShieldOff } from 'lucide-react';
import { Button } from '@geocodio/console-ui';
import { JobFailure } from '@/components/async/JobFailure';
import { PendingAction } from '@/components/async/PendingAction';
import { useRouterAction } from '@/lib/useRouterAction';
import { reset } from '@/routes/threads/settings';
import type { ThreadEventDataMap } from '@/types/thread-events';
import type { ThreadPageData } from '@/types/threads';
import { RUN_KIND, useThreadRun } from '../actions/threadActionRuns';
import { Timestamp } from '../conversation/Timestamp';

/**
 * A session that runs without auto mode: its steps stay held, and the row says why. A turn that stopped names the setting,
 * or else the cause: the settings check (a settings file that changed or differs from the default branch) says the
 * Claude settings changed, anything else that auto mode is off. The latest such row (`threadId` set) carries "Reset settings" while the
 * settings check keeps the thread stopped, for the people who may answer its held steps.
 */
export function AutoModeOffRow({ off, at, threadId = null }: { off: ThreadEventDataMap['auto_mode.off']; at: string | null; threadId?: string | null }) {
    if (off.blocked === true) {
        return (
            <div className="flex flex-col gap-2 @min-[34rem]:ml-9">
                <div className="row-enter flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1.5 rounded-card border border-hair bg-panel-2 px-3 py-2 text-[12.5px] leading-[18px] text-muted" data-testid="auto-mode-blocked">
                    <CircleSlash size={14} className="shrink-0 text-fail" aria-hidden />
                    <b className="shrink-0 font-semibold text-body">{off.settingsChanged === true ? 'Turn stopped: Claude settings changed' : 'Turn stopped: auto mode is off'}</b>
                    <span className="min-w-[10rem] flex-1 font-mono text-[11.5px] [overflow-wrap:anywhere]">
                        · {off.setting ?? off.cause}
                    </span>
                    {threadId !== null && <SettingsReset threadId={threadId} />}
                    {at !== null && <Timestamp at={at} className="shrink-0 text-faint" />}
                </div>
                {threadId !== null && <SettingsResetProgress threadId={threadId} />}
            </div>
        );
    }

    return (
        <div className="row-enter flex min-w-0 items-center gap-2 rounded-card border border-hair bg-panel-2 px-3 py-2 text-[12.5px] leading-[18px] text-muted @min-[34rem]:ml-9" data-testid="auto-mode-off">
            <ShieldOff size={14} className="shrink-0 text-fail" aria-hidden />
            <b className="shrink-0 font-semibold text-body">Auto mode is off for this session</b>
            <span className="min-w-0 flex-1 truncate" title={off.cause}>
                · {off.cause}
            </span>
            {at !== null && <Timestamp at={at} className="shrink-0 text-faint" />}
        </div>
    );
}

function useSettingsReset(threadId: string) {
    const { settingsStop } = usePage<{ settingsStop?: ThreadPageData['settingsStop'] }>().props;
    const run = useThreadRun(RUN_KIND.resetSettings);
    const action = useRouterAction();
    const send = () => action.run('reset', 'post', reset.url(threadId));

    return { canReset: settingsStop?.canReset === true, ownerTitle: settingsStop?.ownerTitle ?? null, run, action, send };
}

function SettingsReset({ threadId }: { threadId: string }) {
    const { canReset, ownerTitle, run, action, send } = useSettingsReset(threadId);

    if (ownerTitle !== null) {
        return (
            <span className="shrink-0 text-faint" data-testid="settings-reset-owner">
                Reset it from {ownerTitle}
            </span>
        );
    }

    if (!canReset) {
        return null;
    }

    return (
        <Button className="shrink-0" icon={<RotateCcw size={13} />} pending={action.isPending('reset') || run?.status === 'pending'} pendingLabel="Resetting…" disabled={action.busy || run?.status === 'pending'} onClick={send} data-testid="settings-reset">
            Reset settings
        </Button>
    );
}

function SettingsResetProgress({ threadId }: { threadId: string }) {
    const { canReset, run, action, send } = useSettingsReset(threadId);

    if (!canReset || run === null) {
        return null;
    }

    if (run.status === 'pending') {
        return <PendingAction run={run} status="Resetting the settings" />;
    }

    return run.status === 'failed' ? <JobFailure title="Settings not reset" message={run.message} onRetry={send} isRetrying={action.isPending('reset')} /> : null;
}
