import { EmptyState, Skeleton } from '@geocodio/console-ui';
import { usePoll } from '@inertiajs/react';
import { CircleAlert, Database } from 'lucide-react';
import type { ReactNode } from 'react';
import { Callout } from '@/components/approvals/Callout';
import { useNow } from '@/components/activity/Elapsed';
import { DocsLink } from '@/components/datasets/DocsLink';
import { DatasetRequestCard } from '@/components/datasets/DatasetRequestCard';
import { DatasetStatusCard } from '@/components/datasets/DatasetStatusCard';
import { SectionIntro } from '@/components/repositories/settings/SettingsCard';
import { AppLayout } from '@/layouts/AppLayout';
import { RepositorySettingsLayout } from '@/layouts/RepositorySettingsLayout';
import { useRouterAction } from '@/lib/useRouterAction';
import type { ActionRun, Fetched } from '@/types/async';
import type { DatasetDocs, RepositoryDataset } from '@/types/datasets';
import type { YakConfig } from '@/types/repositories';
import type { RepositorySettingsHeader } from '@/types/repositorySettings';
import type { PageProps } from '@/types/shared';

type Props = PageProps<{
    header: RepositorySettingsHeader;
    dataset: RepositoryDataset;
    canApprove: boolean;
    datasetDocs: DatasetDocs;
    yakConfig: Fetched<YakConfig>;
    actionRuns?: Record<string, ActionRun>;
}>;

const EXAMPLE = `data:
  name: test database
  mount_path: /data/database
  command: .yak/data.sh
  secrets: [DATABASE_TOKEN]
  size_gb: 50`;

export default function Dataset({ header, dataset, canApprove, datasetDocs, yakConfig, actionRuns }: Props) {
    const action = useRouterAction();
    const now = useNow(30_000);
    // The size of a running download changes without a live event.
    usePoll(10_000, { only: ['dataset'] });

    return (
        <RepositorySettingsLayout header={header} yakConfig={yakConfig} actionRuns={actionRuns} liveProps={['dataset', 'header']} active="dataset">
            <SectionIntro title={dataset.name ?? 'Dataset'} description={<>Large data that Yak downloads once and copies into every thread and preview of this repository. <DocsLink href={datasetDocs.overview}>How datasets work</DocsLink></>} />
            {dataset.state === 'none' && yakConfig.state === 'loading' ? (
                <div role="status" aria-label="Reading the config" data-testid="dataset-loading"><Skeleton className="mb-4 h-24 w-full rounded-card" /><Skeleton className="h-72 w-full rounded-card" /></div>
            ) : dataset.state === 'none' ? (
                <div className="rounded-card border border-hair bg-panel shadow-card" data-testid="dataset-empty">
                    <EmptyState
                        icon={<Database size={20} />}
                        title="This repository has no dataset"
                        body="Add a data block to .yak/config.yml when tests or previews need a large file or database. After the merge, an admin approves it here."
                        action={<DocsLink href={datasetDocs.setUp}>Set up a dataset</DocsLink>}
                    />
                    <pre tabIndex={0} aria-label="Example of a data block" className="mx-auto mb-8 w-fit max-w-[calc(100%-2.5rem)] overflow-x-auto rounded-control bg-panel-2 px-4 py-3 text-left font-mono text-[12px] leading-relaxed">{EXAMPLE}</pre>
                </div>
            ) : (
                <>
                    {header.isPublic && !['blocked', 'removed'].includes(dataset.state) && (
                        <div className="mb-4" data-testid="dataset-public-note"><Callout tone="warn" icon={<CircleAlert size={16} aria-hidden className="text-warn" />}>
                            {header.isVisibilityUnknown ? 'Yak does not know yet whether this repository is public. Until it does, threads and previews get no dataset.' : 'This repository is public, so its threads and previews get no dataset, also after an approval.'}
                        </Callout></div>
                    )}
                    {!canApprove && <p className="mb-4 text-[13px] text-muted" data-testid="dataset-admin-note">Only an admin of Yak approves a dataset, or turns it off.</p>}
                    <DatasetStatusCard slug={header.slug} data={dataset} canApprove={canApprove} docs={datasetDocs} now={now} action={action} />
                    {dataset.state !== 'removed' && <DatasetRequestCard slug={header.slug} data={dataset} canApprove={canApprove && dataset.state !== 'blocked'} isPublic={header.isPublic} docsUrl={datasetDocs.approve} action={action} />}
                </>
            )}
        </RepositorySettingsLayout>
    );
}

Dataset.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
