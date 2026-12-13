import { cn } from '@geocodio/console-ui';
import type { HeaderPill, HeaderPillTone } from '@/threads/phoneHeader';

const TONE: Record<HeaderPillTone, string> = {
    ok: 'bg-ok-soft text-ok',
    warn: 'bg-warn-soft text-warn',
    fail: 'bg-fail-soft text-fail',
    info: 'bg-info-soft text-info',
    accent: 'bg-accent-soft text-accent-text',
    merged: 'bg-merged-soft text-merged',
    neutral: 'bg-panel-2 text-muted',
};

/** The state of a thread in one or two words, next to its title. */
export function StatusPill({ status, className, testId = 'thread-status-pill' }: { status: HeaderPill | null; className?: string; testId?: string }) {
    if (status === null) {
        return null;
    }

    return (
        <span className={cn('inline-flex h-5 shrink-0 items-center rounded-pill px-2 text-[12px] font-medium whitespace-nowrap', TONE[status.tone], className)} data-testid={testId}>
            {status.label}
        </span>
    );
}
