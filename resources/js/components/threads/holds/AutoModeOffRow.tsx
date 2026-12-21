import { CircleSlash, ShieldOff } from 'lucide-react';
import type { ThreadEventDataMap } from '@/types/thread-events';
import { Timestamp } from '../conversation/Timestamp';

/** A session that runs without auto mode: its steps stay held, and the row says why. A turn the repository settings stopped names the setting. */
export function AutoModeOffRow({ off, at }: { off: ThreadEventDataMap['auto_mode.off']; at: string | null }) {
    if (off.blocked === true) {
        return (
            <div className="row-enter flex min-w-0 items-center gap-2 rounded-card border border-hair bg-panel-2 px-3 py-2 text-[12.5px] leading-[18px] text-muted @min-[34rem]:ml-9" data-testid="auto-mode-blocked">
                <CircleSlash size={14} className="shrink-0 text-fail" aria-hidden />
                <b className="shrink-0 font-semibold text-body">Turn not run: repository settings turn auto mode off</b>
                {off.setting != null && (
                    <span className="min-w-0 flex-1 truncate font-mono text-[11.5px]" title={off.setting}>
                        · {off.setting}
                    </span>
                )}
                {off.setting == null && <span className="flex-1" />}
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
