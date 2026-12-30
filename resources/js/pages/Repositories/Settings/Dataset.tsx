import { EmptyState, Skeleton } from '@geocodio/console-ui';
import { usePoll } from '@inertiajs/react';
import { BookOpen, Database } from 'lucide-react';
import type { ReactNode } from 'react';
import { useNow } from '@/components/activity/Elapsed';
import { DatasetRequestCard } from '@/components/datasets/DatasetRequestCard';
import { DatasetStatusCard } from '@/components/datasets/DatasetStatusCard';
import { SectionIntro } from '@/components/repositories/settings/SettingsCard';
import { AppLayout } from '@/layouts/AppLayout';
import { RepositorySettingsLayout } from '@/layouts/RepositorySettingsLayout';
import { useRouterAction } from '@/lib/useRouterAction';
import type { ActionRun, Fetched } from '@/types/async';
import type { RepositoryDataset } from '@/types/datasets';
import type { YakConfig } from '@/types/repositories';
import type { RepositorySettingsHeader } from '@/types/repositorySettings';
import type { PageProps } from '@/types/shared';

type Props = PageProps<{
    header: RepositorySettingsHeader;
    dataset: RepositoryDataset;
    canApprove: boolean;
    datasetDocsUrl: string;
    yakConfig: Fetched<YakConfig>;
    actionRuns?: Record<string, ActionRun>;
}>;

const EXAMPLE = `data:
  name: test database
  mount_path: /data/database
  command: .yak/data.sh
  secrets: [DATABASE_TOKEN]
  size_gb: 50`;

export default function Dataset({ header, dataset, canApprove, datasetDocsUrl, yakConfig, actionRuns }: Props) {
    const action = useRouterAction();
    const now = useNow(30_000);
    // The size of a running download changes without a live event.
    usePoll(10_000, { only: ['dataset'] });

    return (
        <RepositorySettingsLayout header={header} yakConfig={yakConfig} actionRuns={actionRuns} liveProps={['dataset', 'header']} active="dataset">
            <SectionIntro title={dataset.name ?? 'Dataset'} description="Large data that Yak downloads once and copies into every sandbox and preview of this repository." />
            {dataset.state === 'none' && yakConfig.state === 'loading' ? (
                <div role="status" aria-label="Reading the config" data-testid="dataset-loading"><Skeleton className="mb-4 h-24 w-full rounded-card" /><Skeleton className="h-72 w-full rounded-card" /></div>
            ) : dataset.state === 'none' ? (
                <div className="rounded-card border border-hair bg-panel shadow-card" data-testid="dataset-empty">
                    <EmptyState
                        icon={<Database size={20} />}
                        title="This repository has no dataset"
                        body="Add a data block to .yak/config.yml when tests or previews need a large file or database. After the merge, an admin approves it here."
                        action={<a href={datasetDocsUrl} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 text-[12.5px] text-accent-text hover:underline"><BookOpen size={13} /> How datasets work</a>}
                    />
                    <pre tabIndex={0} aria-label="Example of a data block" className="mx-auto mb-8 w-fit max-w-[calc(100%-2.5rem)] overflow-x-auto rounded-control bg-panel-2 px-4 py-3 text-left font-mono text-[12px] leading-relaxed">{EXAMPLE}</pre>
                </div>
            ) : (
                <>
                    {!canApprove && <p className="mb-4 text-[13px] text-muted" data-testid="dataset-admin-note">Only an admin of Yak approves a dataset, or turns it off.</p>}
                    <DatasetStatusCard slug={header.slug} data={dataset} canApprove={canApprove} now={now} action={action} />
                    {dataset.state !== 'removed' && <DatasetRequestCard slug={header.slug} data={dataset} canApprove={canApprove && dataset.state !== 'blocked'} docsUrl={datasetDocsUrl} action={action} />}
                </>
            )}
        </RepositorySettingsLayout>
    );
}

Dataset.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
