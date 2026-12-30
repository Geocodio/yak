import { Button, ConfirmDialog, StatusPill } from '@geocodio/console-ui';
import { RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { datasetStatus } from '@/components/datasets/datasetStatus';
import { DocsLink } from '@/components/datasets/DocsLink';
import { formatBytes } from '@/lib/format';
import type { useRouterAction } from '@/lib/useRouterAction';
import dataset from '@/routes/repos/dataset';
import type { DatasetDocs, RepositoryDataset } from '@/types/datasets';

/** What the dataset does now, the end of a failed download's output, and the buttons that start or stop updates. */
export function DatasetStatusCard({ slug, data, canApprove, docs, now, action }: { slug: string; data: RepositoryDataset; canApprove: boolean; docs: DatasetDocs; now: number; action: ReturnType<typeof useRouterAction> }) {
    const [isTurningOff, setIsTurningOff] = useState(false);
    const status = datasetStatus(data, now);
    const isOn = ['updating', 'missing_login', 'paused', 'failed', 'queued', 'ready', 'changed'].includes(data.state);
    const turnOff = () => action.run('disable', 'post', dataset.disable.url(slug), {}, { onSuccess: () => setIsTurningOff(false) });

    return (
        <section className="mb-4 rounded-card border border-hair bg-panel p-5 shadow-card" aria-labelledby="dataset-status-title" data-testid="dataset-status" data-state={data.state}>
            <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
                <div className="min-w-0 flex-1 basis-72">
                    <div className="flex flex-wrap items-center gap-x-2.5 gap-y-1">
                        <h3 id="dataset-status-title" className="text-[14px] font-semibold">{status.title}</h3>
                        {status.label !== status.title && <StatusPill tone={status.tone} label={status.label} pulse={data.state === 'updating'} />}
                    </div>
                    <p className="mt-1 max-w-[62ch] text-[13px] leading-relaxed text-muted">{status.text}</p>
                    <p className="mt-1.5">{data.state === 'failed' ? <DocsLink href={docs.failed}>What to do when a download fails</DocsLink> : <DocsLink href={docs.status}>What each status means</DocsLink>}</p>
                </div>
                {canApprove && isOn && (
                    <div className="flex flex-wrap items-center gap-2">
                        {status.canUpdate && (
                            <Button icon={<RefreshCw size={13} />} pending={action.isPending('retry')} pendingLabel="Starting…" onClick={() => action.run('retry', 'post', dataset.retry.url(slug))} data-testid="dataset-update">
                                {data.state === 'failed' ? 'Retry now' : 'Update now'}
                            </Button>
                        )}
                        <Button variant="tertiary" onClick={() => setIsTurningOff(true)} data-testid="dataset-disable">Turn off</Button>
                    </div>
                )}
            </div>
            {data.state === 'updating' && (
                <dl className="mt-4 flex flex-wrap gap-x-8 gap-y-2 border-t border-hair pt-4 text-[13px]" data-testid="dataset-progress">
                    {data.startedAt !== null && <div><dt className="text-[12px] text-muted">Running for</dt><dd className="tnum font-medium">{datasetElapsed(data.startedAt, now)}</dd></div>}
                    <div><dt className="text-[12px] text-muted">In the folder</dt><dd className="tnum font-medium">{data.downloadedBytes === null ? 'Not measured yet' : formatBytes(data.downloadedBytes)}</dd></div>
                </dl>
            )}
            {data.output !== null && (
                <figure className="mt-4">
                    <figcaption className="mb-1.5 text-[12px] text-muted">End of the output. Yak replaces login values.</figcaption>
                    <pre tabIndex={0} aria-label="End of the output" className="max-h-56 overflow-auto rounded-control bg-panel-2 px-3 py-2.5 font-mono text-[12px] leading-relaxed" data-testid="dataset-output">{data.output}</pre>
                </figure>
            )}
            <ConfirmDialog
                open={isTurningOff}
                onOpenChange={setIsTurningOff}
                title={`Turn off the dataset of ${slug}?`}
                body={`${data.state === 'updating' ? 'Yak stops the download that runs now and starts no new one.' : 'Yak starts no new downloads.'} Sandboxes keep the data they have. To turn it on again, an admin approves it again.`}
                confirmLabel="Turn off"
                confirmTestId="dataset-disable-confirm"
                busy={action.isPending('disable')}
                onConfirm={turnOff}
            />
        </section>
    );
}

function datasetElapsed(startedAt: string, now: number): string {
    const minutes = Math.max(0, Math.floor((now - Date.parse(startedAt)) / 60_000));

    return minutes < 1 ? 'Less than a minute' : minutes < 60 ? `${minutes} min` : `${Math.floor(minutes / 60)} h ${minutes % 60} min`;
}
