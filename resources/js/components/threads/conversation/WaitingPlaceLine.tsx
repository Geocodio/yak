import { Button } from '@geocodio/console-ui';
import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { formatSeconds } from '@/lib/formatSeconds';
import { runNext } from '@/routes/threads';
import type { WaitingForPlace } from '@/types/redesign';

const ordinal = (place: number): string => {
    const rest = place % 100;

    if (rest >= 11 && rest <= 13) {
        return `${place}th`;
    }

    return `${place}${{ 1: 'st', 2: 'nd', 3: 'rd' }[place % 10] ?? 'th'}`;
};

/**
 * The place in line of a thread that waits for a free sandbox: its place, since when, what runs now and, for a person
 * who can drive it, "Run next". Renders nothing while the page has no place for this thread.
 */
export function WaitingPlaceLine({ threadId, readonly = false }: { threadId: string; readonly?: boolean }) {
    const place = usePage<{ waitingForPlace?: WaitingForPlace | null }>().props.waitingForPlace ?? null;
    const [isPressing, setIsPressing] = useState(false);

    if (place === null) {
        return null;
    }

    const press = () => {
        router.post(runNext.url(threadId), {}, { preserveScroll: true, onStart: () => setIsPressing(true), onFinish: () => setIsPressing(false) });
    };

    return (
        <div className="mt-3 rounded-card bg-app p-3" data-testid="waiting-place" data-place={place.place}>
            <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
                <p className="text-[13px] text-body" role="status">
                    <strong className="font-medium">{place.isNext ? 'Next in line' : `${ordinal(place.place)} in line`}</strong>
                    <span className="text-muted">{place.total > 1 && ` of ${place.total}`}, waiting for {formatSeconds(Math.max(0, Math.round((Date.now() - new Date(place.since).getTime()) / 1000)))}</span>
                </p>
                {place.canRunNext && !readonly && (
                    <Button variant="secondary" onClick={press} pending={isPressing} aria-label="Run this thread next" data-testid="waiting-run-next">
                        Run next
                    </Button>
                )}
            </div>
            {place.running.length > 0 && (
                <ul className="mt-2 flex flex-col gap-0.5 border-t border-hair pt-2 text-[12px] text-muted" aria-label="Running now" data-testid="waiting-running">
                    {place.running.map((entry, index) => (
                        <li key={index} className="flex min-w-0 items-baseline justify-between gap-3">
                            <span className="min-w-0 truncate">{entry.title ?? 'A thread you cannot open'}</span>
                            <span className="shrink-0 tabular-nums">running for {formatSeconds(entry.seconds)}</span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
