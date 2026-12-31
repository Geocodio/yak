import { Badge, Button } from '@geocodio/console-ui';
import { Link, usePage } from '@inertiajs/react';
import { CircleAlert, CircleCheck, KeyRound, Server } from 'lucide-react';
import type { ReactNode } from 'react';
import { sizeText } from '@/components/datasets/datasetStatus';
import { SettingRow, SettingsCard } from '@/components/repositories/settings/SettingsCard';
import type { useRouterAction } from '@/lib/useRouterAction';
import dataset from '@/routes/repos/dataset';
import { datasetLogins } from '@/routes/settings';
import type { DatasetLoginState, RepositoryDataset } from '@/types/datasets';

const LOGIN_STATE: Record<DatasetLoginState, { icon: ReactNode; text: string }> = {
    saved: { icon: <CircleCheck size={14} className="text-ok" aria-hidden />, text: 'Saved in Yak' },
    server: { icon: <Server size={14} className="text-muted" aria-hidden />, text: 'Set on the server' },
    missing: { icon: <CircleAlert size={14} className="text-warn" aria-hidden />, text: 'No value yet' },
};

const plural = (count: number, noun: string) => `${count} ${noun}${count === 1 ? '' : 's'}`;

function Logins({ data, canApprove }: { data: RepositoryDataset; canApprove: boolean }) {
    if (data.command === null) {
        return (
            <div className="mt-2 flex items-start gap-2 text-[13px]">
                <span className="mt-0.5 shrink-0">{LOGIN_STATE[data.missingSettings.length === 0 ? 'server' : 'missing'].icon}</span>
                <span className="min-w-0 [overflow-wrap:anywhere]">S3 store of this server{data.missingSettings.length > 0 && <span className="block text-[12px] text-muted">The server has no value for <span className="font-mono">{data.missingSettings.join(', ')}</span>.</span>}</span>
            </div>
        );
    }

    return (
        <ul className="mt-2 divide-y divide-hair overflow-hidden rounded-control border border-hair" aria-label="Logins">
            {data.logins.map((login) => {
                const { icon, text } = LOGIN_STATE[login.state];

                return (
                    <li key={login.name} className="flex min-h-10 flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2" data-testid={`dataset-login-${login.name}`}>
                        <span className="flex min-w-0 flex-1 basis-52 items-center gap-2">
                            <KeyRound size={13} className="shrink-0 text-faint" aria-hidden />
                            <span className="min-w-0 font-mono text-[12.5px] [overflow-wrap:anywhere]">{login.name}</span>
                            {login.isNew && <Badge tone="info">New</Badge>}
                        </span>
                        <span className="flex items-center gap-1.5 text-[12.5px] text-muted">{icon}{text}</span>
                        {canApprove && login.state === 'missing' && <Link href={datasetLogins.url({ query: { login: login.name } })} className="text-[12.5px] font-medium text-accent-text underline-offset-2 hover:underline" aria-label={`Add a value for ${login.name}`}>Add a value</Link>}
                    </li>
                );
            })}
        </ul>
    );
}

/** Everything the `data:` block asks for, and the button that approves exactly that. */
export function DatasetRequestCard({ slug, data, canApprove, isPublic, docsUrl, action }: { slug: string; data: RepositoryDataset; canApprove: boolean; isPublic: boolean; docsUrl: string; action: ReturnType<typeof useRouterAction> }) {
    const error = usePage().props.errors.settings;
    const needsApproval = ['approval', 'changed', 'off'].includes(data.state);
    const isSizeNew = data.state === 'changed' && data.approvedSizeGb !== undefined && data.approvedSizeGb !== data.sizeGb;
    const isWaiting = data.logins.some((login) => login.state === 'missing') || data.missingSettings.length > 0;
    const count = data.loginNames.length;
    const size = data.sizeGb === null ? 'any size' : `up to ${data.sizeGb.toLocaleString('en-US')} GB`;

    return (
        <SettingsCard title="What the repository asks for" description={<>From the <span className="font-mono text-[12px]">data</span> block of <span className="font-mono text-[12px]">.yak/config.yml</span> on the default branch.</>} docsHref={docsUrl} testId="dataset-request">
            <SettingRow
                label="Logins"
                description={count === 0 ? 'The download needs no login.' : 'Only the download gets them. Threads and previews never do.'}
                below={
                    <>
                        {count > 0 && <Logins data={data} canApprove={canApprove} />}
                        {data.droppedLogins.length > 0 && <p className="mt-2 text-[12px] text-muted">No longer asks for <span className="font-mono">{data.droppedLogins.join(', ')}</span>.</p>}
                    </>
                }
            />
            <SettingRow label="Disk space" description="The download stops when it needs more than you approved.">
                <span className="flex flex-wrap items-center gap-2 text-[13px]">
                    {isSizeNew && <span className="text-muted">Approved: {data.approvedSizeGb == null ? 'no limit' : `${data.approvedSizeGb.toLocaleString('en-US')} GB`}</span>}
                    <span className="tnum font-medium">{sizeText(data.sizeGb)}</span>
                    {isSizeNew && <Badge tone="info">New</Badge>}
                </span>
            </SettingRow>
            <SettingRow label={data.command === null ? 'S3 folder' : 'Download command'} description={data.command === null ? 'Yak copies the newest version from here.' : 'Runs in a sandbox of its own, from the default branch.'}>
                <code className="block max-w-full font-mono text-[12.5px] [overflow-wrap:anywhere]">{data.command ?? data.prefix}</code>
            </SettingRow>
            <SettingRow label="Folder in sandboxes" description={isPublic ? 'Threads and previews of a public repository get no copy.' : 'Each thread and preview gets its own copy here.'}>
                <code className="block max-w-full font-mono text-[12.5px] [overflow-wrap:anywhere]">{data.mountPath}</code>
            </SettingRow>
            <SettingRow label="Looks for new data">
                <span className="text-[13px]">{data.checkEveryHours === 1 ? 'Every hour' : `Every ${data.checkEveryHours} hours`}</span>
            </SettingRow>
            {needsApproval && canApprove && (
                <div className="-mx-5 -mb-5 mt-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-3 rounded-b-card border-t border-hair bg-panel-2/55 px-5 py-4" data-testid="dataset-approval">
                    <div className="min-w-0 flex-1 basis-72 text-[13px]">
                        <p className="font-medium">You approve {count === 0 ? 'no logins' : data.command === null ? 'the S3 store' : plural(count, 'login')} and {size}.</p>
                        {error ? <p role="alert" className="mt-0.5 text-[12.5px] text-fail">{error} This page shows the newest settings now.</p>
                            : <p className="mt-0.5 text-[12.5px] text-muted">{isWaiting ? 'The download starts when every login has a value.' : 'Yak asks again when the repository wants other logins or more space.'}</p>}
                    </div>
                    <Button variant="primary" pending={action.isPending('enable')} pendingLabel="Approving…" onClick={() => action.run('enable', 'post', dataset.enable.url(slug), { secret_names: data.loginNames, size_gb: data.sizeGb })} data-testid="dataset-approve">
                        {isWaiting ? 'Approve' : 'Approve and download'}
                    </Button>
                </div>
            )}
        </SettingsCard>
    );
}
