import { CircleSlash, ShieldOff } from 'lucide-react';
import type { ThreadEventDataMap } from '@/types/thread-events';
import { Timestamp } from '../conversation/Timestamp';

/**
 * A session that runs without auto mode: its steps stay held, and the row says why. A turn that stopped names the setting,
 * or else the cause: the settings check (a settings file that changed or differs from the default branch) says the
 * Claude settings changed, anything else that auto mode is off. The settings check that keeps the thread stopped now
 * shows as a `SettingsStopCard` instead.
 */
export function AutoModeOffRow({ off, at }: { off: ThreadEventDataMap['auto_mode.off']; at: string | null }) {
    if (off.blocked === true) {
        return (
            <div className="row-enter flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1.5 rounded-card border border-hair bg-panel-2 px-3 py-2 text-[12.5px] leading-[18px] text-muted @min-[34rem]:ml-9" data-testid="auto-mode-blocked">
                <CircleSlash size={14} className="shrink-0 text-fail" aria-hidden />
                <b className="shrink-0 font-semibold text-body">{off.settingsChanged === true ? 'Turn stopped: Claude settings changed' : 'Turn stopped: auto mode is off'}</b>
                <span className="min-w-[10rem] flex-1 font-mono text-[11.5px] [overflow-wrap:anywhere]">
                    · {off.setting ?? off.cause}
                </span>
                {at !== null && <Timestamp at={at} className="shrink-0 text-faint" />}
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
