import { Link, usePoll } from '@inertiajs/react';
import { StatusPill } from '@geocodio/console-ui';
import { useEffect, useState } from 'react';
import { useEmbed } from '@/embed/useEmbed';
import embedPrReviews from '@/routes/app/embed/pr-reviews';
import type { PrReviewInProgressRow } from '@/types/prReviews';

function formatElapsed(totalSeconds: number): string {
    const seconds = Math.max(0, totalSeconds);
    const minutes = Math.floor(seconds / 60);

    return minutes === 0 ? `${seconds}s` : `${minutes}m ${String(seconds % 60).padStart(2, '0')}s`;
}

/** Running reviews count from when they started, queued ones from when they were queued. */
function elapsedSeconds(row: PrReviewInProgressRow, now: number): number {
    return Math.floor((now - Date.parse(row.status === 'running' ? (row.startedAt ?? row.createdAt) : row.createdAt)) / 1000);
}

/** The reviews that are queued or running, each linking to its per-PR page. Hidden while there are none. */
export function InProgressStrip({ rows }: { rows: PrReviewInProgressRow[] }) {
    const isEmbed = useEmbed() !== null;
    const [now, setNow] = useState(() => Date.now());

    usePoll(5000, { only: ['inProgress'] });

    useEffect(() => {
        if (rows.length === 0) {
            return;
        }

        const timer = window.setInterval(() => setNow(Date.now()), 1000);

        return () => window.clearInterval(timer);
    }, [rows.length]);

    if (rows.length === 0) {
        return null;
    }

    return (
        <section className="mx-4 mt-3 overflow-hidden rounded-card border border-hair bg-panel shadow-card sm:mx-5" data-testid="pr-review-in-progress">
            <header className="flex items-center gap-2 border-b border-hair px-4 py-2 text-[12px] text-muted">
                <b className="text-body">In progress</b>
                <span className="tnum">{rows.length}</span>
                <span className="flex-1" />
                <span>Updates every 5 seconds</span>
            </header>
            <ul>
                {rows.map((row) => (
                    <li key={row.id} className="border-b border-hair last:border-b-0">
                        <Link
                            href={isEmbed ? embedPrReviews.show.url({ repoSlug: row.repoSlug, prNumber: row.prNumber }) : row.url}
                            className="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2 text-[13px] hover:bg-panel-2"
                            data-testid={`pr-review-in-progress-${row.id}`}
                            data-status={row.status}
                        >
                            <StatusPill tone={row.status === 'running' ? 'info' : 'idle'} label={row.status === 'running' ? 'Running' : 'Queued'} pulse />
                            <span className="tnum text-muted">#{row.prNumber}</span>
                            <span className="min-w-0 flex-1 truncate text-body" title={row.title}>
                                {row.title}
                            </span>
                            <span className="text-[12px] text-muted">{row.repoSlug}</span>
                            <span className="tnum min-w-[72px] text-right text-[12px] text-muted" data-testid="pr-review-in-progress-elapsed">
                                {row.status === 'queued' ? 'waiting ' : ''}
                                {formatElapsed(elapsedSeconds(row, now))}
                            </span>
                        </Link>
                    </li>
                ))}
            </ul>
        </section>
    );
}
