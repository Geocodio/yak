import { Button, cn } from '@geocodio/console-ui';
import { Loader2, RefreshCw, WifiOff } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { formatAgo } from '@/lib/format';
import { useContentEntrance } from '@/lib/useContentEntrance';
import type { Fetched } from '@/types/async';
import { fetchedView } from './asyncState';

type Props<T> = {
    fetched: Fetched<T>;
    /** What Yak is reading, e.g. "Reading checks from GitHub". */
    label: string;
    /** Placeholder with the real shape of the content, so nothing jumps when data lands. */
    skeleton: ReactNode;
    children: (data: T) => ReactNode;
    onRetry?: () => void;
    /** The outside service, e.g. "GitHub". */
    source?: string;
    testId?: string;
};

/** Re-renders every few seconds so "Updated 2 min ago" and the refreshing hint follow the clock. */
function useNow(isTicking: boolean): number {
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        setNow(Date.now());

        if (!isTicking) {
            return undefined;
        }

        const timer = setInterval(() => setNow(Date.now()), 5000);

        return () => clearInterval(timer);
    }, [isTicking]);

    return now;
}

function RetryButton({ onRetry }: { onRetry?: () => void }) {
    return onRetry ? (
        <Button icon={<RefreshCw size={13} />} onClick={onRetry}>
            Retry
        </Button>
    ) : null;
}

/**
 * Shows data that Yak reads from an outside service in the background: a skeleton while nothing is cached,
 * the content with a quiet hint while it refreshes, and the last known content with a notice when the
 * service cannot be reached.
 */
export function FetchedSection<T>({ fetched, label, skeleton, children, onRetry, source = 'the service', testId = 'fetched-section' }: Props<T>) {
    const now = useNow(fetched.state === 'refreshing');
    const view = fetchedView(fetched, now);
    const data = fetched.data;
    const entrance = useContentEntrance(view === 'skeleton');

    if (view === 'skeleton') {
        return (
            <div data-testid={testId} data-state="loading" aria-busy="true">
                <div role="status" className="mb-2 flex items-center justify-end gap-1.5 text-[12px] text-faint">
                    <Loader2 size={13} className="animate-spin motion-reduce:animate-none" aria-hidden="true" />
                    {label}
                </div>
                {skeleton}
            </div>
        );
    }

    if (view === 'empty-unreachable' || data === null) {
        return (
            <div data-testid={testId} data-state="unreachable" role="status" className={cn('flex items-center gap-2 rounded-card border border-hair bg-warn-soft px-4 py-3 text-[13px] text-warn', entrance)}>
                <WifiOff size={14} className="shrink-0" aria-hidden="true" />
                <span className="min-w-0 flex-1">Could not reach {source}.</span>
                <RetryButton onRetry={onRetry} />
            </div>
        );
    }

    return (
        <div className={entrance} data-testid={testId} data-state={view === 'refreshing' ? 'refreshing' : view === 'stale-unreachable' ? 'unreachable' : 'ready'}>
            {view === 'stale-unreachable' && (
                <div role="status" className="mb-2 flex items-center gap-2 rounded-card border border-hair bg-warn-soft px-3.5 py-2 text-[12.5px] text-warn">
                    <WifiOff size={13} className="shrink-0" aria-hidden="true" />
                    <span className="min-w-0 flex-1">
                        Could not reach {source}.{fetched.updatedAt !== null && ` Showing data from ${formatAgo(fetched.updatedAt, now)}.`}
                    </span>
                    <RetryButton onRetry={onRetry} />
                </div>
            )}
            {view === 'refreshing' && fetched.updatedAt !== null && (
                <div role="status" className="mb-2 flex items-center justify-end gap-1.5 text-[12px] text-faint">
                    <RefreshCw size={12} className="animate-spin motion-reduce:animate-none" aria-hidden="true" />
                    Updated {formatAgo(fetched.updatedAt, now)}, refreshing
                </div>
            )}
            {children(data)}
        </div>
    );
}
