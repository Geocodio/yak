import { Head, router, usePage } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { Loader2, RotateCw } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsLayout } from '@/layouts/SettingsLayout';
import { HealthRow } from '@/components/health/HealthRow';
import { isWaitingOn } from '@/components/async/asyncState';
import { useLiveProps } from '@/components/async/useLiveProps';
import { refresh } from '@/routes/health';
import type { Fetched } from '@/types/async';
import type { HealthCheckMeta, HealthResultData } from '@/types/health';
import type { PageProps } from '@/types/shared';

type Props = PageProps<{
    systemChecks: HealthCheckMeta[];
    channelChecks: HealthCheckMeta[];
    systemResults: Record<string, Fetched<HealthResultData>>;
    channelResults: Record<string, Fetched<HealthResultData>>;
}>;

export default function Index({ systemChecks, channelChecks, systemResults, channelResults }: Props) {
    const [refreshing, setRefreshing] = useState(false);
    const userId = usePage<PageProps>().props.auth.user?.id;
    const fetched = [...Object.values(systemResults), ...Object.values(channelResults)];
    useLiveProps({ channel: userId === undefined ? null : `user.${userId}`, props: ['systemResults', 'channelResults'], isWaiting: isWaitingOn(fetched) });

    const refreshAll = () => {
        setRefreshing(true);
        router.post(
            refresh.url(),
            {},
            {
                preserveScroll: true,
                onFinish: () => setRefreshing(false),
            },
        );
    };

    return (
        <>
            <Head title="Health" />
            <SettingsLayout
                slug="health"
                action={
                    <Button icon={<RotateCw size={14} />} pending={refreshing} onClick={refreshAll} data-testid="health-refresh-all">
                        Refresh all
                    </Button>
                }
            >
                <HealthSection title="System" checks={systemChecks} results={systemResults} />

                {channelChecks.length > 0 && (
                    <HealthSection title="Channels" checks={channelChecks} results={channelResults} />
                )}
            </SettingsLayout>
        </>
    );
}

function HealthSection({
    title,
    checks,
    results,
}: {
    title: string;
    checks: HealthCheckMeta[];
    results: Record<string, Fetched<HealthResultData>>;
}) {
    const pendingCount = checks.filter((meta) => results[meta.id]?.state === 'loading').length;
    const headingId = `${title.toLowerCase()}-section-heading`;

    return (
        <section aria-labelledby={headingId} className="mb-8">
            <div className="mb-3 flex items-baseline gap-2">
                <h2 id={headingId} className="text-[14px] font-semibold">
                    {title}
                </h2>
                {pendingCount > 0 ? <PendingCount count={pendingCount} /> : <span className="text-[11px] text-faint">{checks.length} checks</span>}
            </div>
            <div className="overflow-hidden rounded-card border border-hair bg-panel shadow-card">
                {checks.map((meta) => (
                    <HealthRow key={meta.id} meta={meta} fetched={results[meta.id]} />
                ))}
            </div>
        </section>
    );
}

function PendingCount({ count }: { count: number }) {
    return (
        <span className="flex items-center gap-1.5 text-[11px] text-faint" data-testid="health-section-pending">
            <Loader2 size={11} className="animate-spin motion-reduce:animate-none" />
            Running {count} checks…
        </span>
    );
}

Index.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
