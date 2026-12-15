import { router } from '@inertiajs/react';
import { IconButton, StatusPill } from '@geocodio/console-ui';
import { HelpCircle, Loader2, RotateCw, WifiOff } from 'lucide-react';
import { useState } from 'react';
import check from '@/routes/health/check';
import { formatAgo } from '@/lib/format';
import type { Fetched } from '@/types/async';
import { HEALTH_TONE_LABELS, type HealthCheckMeta, type HealthResultData } from '@/types/health';

type Props = {
    meta: HealthCheckMeta;
    fetched: Fetched<HealthResultData> | undefined;
};

/**
 * One health check row. While nothing is cached the row still shows the check's name, so a slow page reads
 * as "working on it". A cached result stays on screen while it refreshes or when the check cannot run.
 */
export function HealthRow({ meta, fetched }: Props) {
    const result = fetched?.data ?? undefined;
    const [refreshing, setRefreshing] = useState(false);

    const refresh = () => {
        setRefreshing(true);
        router.post(
            check.refresh.url(meta.id),
            {},
            {
                preserveScroll: true,
                onFinish: () => setRefreshing(false),
            },
        );
    };

    return (
        <div className="flex flex-wrap items-center gap-x-4 gap-y-2 border-b border-hair px-4 py-5 last:border-b-0 hover:bg-app/60 sm:px-8" data-testid={`health-row-${meta.id}`}>
            {!result ? (
                <>
                    <span
                        className="flex items-center gap-1.5 text-[12px] text-faint"
                        data-testid={`health-row-pending-${meta.id}`}
                    >
                        <Loader2 size={13} className="animate-spin motion-reduce:animate-none" />
                        Checking
                    </span>
                    <div className="min-w-0 flex-1">
                        <div className="mb-0.5 text-[13px] font-medium text-muted">{meta.name}</div>
                    </div>
                </>
            ) : (
                <>
                    <StatusPill tone={result.status} label={HEALTH_TONE_LABELS[result.status]} />
                    <div className="min-w-0 flex-1">
                        <div className="mb-0.5 text-[13px] font-medium text-body">{meta.name}</div>
                        <div className="text-[12px] text-muted">{result.message}</div>
                        {fetched?.state === 'refreshing' && (
                            <div className="mt-0.5 flex items-center gap-1 text-[11px] text-faint" data-testid={`health-row-refreshing-${meta.id}`}>
                                <Loader2 size={11} className="animate-spin motion-reduce:animate-none" aria-hidden="true" />
                                Checked {fetched.updatedAt === null ? 'a while ago' : formatAgo(fetched.updatedAt)}, checking again
                            </div>
                        )}
                        {fetched?.state === 'unreachable' && (
                            <div className="mt-0.5 flex items-center gap-1 text-[11px] text-warn" data-testid={`health-row-unreachable-${meta.id}`}>
                                <WifiOff size={11} aria-hidden="true" />
                                Could not run this check just now. Showing the last result.
                            </div>
                        )}
                    </div>
                    {result.actionUrl && (
                        <a
                            href={result.actionUrl}
                            className="shrink-0 rounded-pill bg-accent px-3 py-1.5 text-[12px] font-medium text-accent-contrast"
                        >
                            {result.actionLabel}
                        </a>
                    )}
                </>
            )}

            {meta.docsUrl && (
                <a
                    href={meta.docsUrl}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="shrink-0 text-faint hover:text-body"
                    title={`Docs for ${meta.name}`}
                    aria-label={`Docs for ${meta.name}`}
                >
                    <HelpCircle size={14} />
                </a>
            )}

            {result && (
                <IconButton label={`Refresh ${meta.name}`} onClick={refresh} className={refreshing ? 'animate-spin motion-reduce:animate-none' : undefined}>
                    <RotateCw size={14} />
                </IconButton>
            )}
        </div>
    );
}
