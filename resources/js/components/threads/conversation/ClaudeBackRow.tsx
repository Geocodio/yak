import { RefreshCw } from 'lucide-react';
import type { ThreadEventDataMap } from '@/types/thread-events';
import { claudeBackWords } from './claudeApiWords';
import { Timestamp } from './Timestamp';

/** Explains a pause in the reply that Yak got over by itself. */
export function ClaudeBackRow({ back, at }: { back: ThreadEventDataMap['claude.back']; at: string | null }) {
    const { title, reason } = claudeBackWords(back);

    return (
        <div className="row-enter flex min-w-0 items-center gap-2 rounded-card border border-hair bg-panel-2 px-3 py-2 text-[12.5px] leading-[18px] text-muted @min-[34rem]:ml-9" data-testid="claude-back">
            <RefreshCw size={14} className="shrink-0" aria-hidden />
            <span className="min-w-0 flex-1">
                <b className="font-semibold text-body">{title}</b> · {reason}
            </span>
            {at !== null && <Timestamp at={at} className="shrink-0 text-faint" />}
        </div>
    );
}
