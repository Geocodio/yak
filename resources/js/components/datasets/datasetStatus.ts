import type { RepositoryDataset } from '@/types/datasets';

export type DatasetTone = 'ok' | 'warn' | 'fail' | 'info' | 'idle';

export type DatasetStatus = { tone: DatasetTone; label: string; title: string; text: string; canUpdate: boolean };

/** `45 minutes`, `6 hours`, `3 days`: the time between two moments, never less than a minute. */
export function timeBetween(from: number, to: number): string {
    const minutes = Math.max(1, Math.round(Math.abs(to - from) / 60_000));
    const [count, unit] = minutes < 60 ? [minutes, 'minute'] : minutes < 48 * 60 ? [Math.round(minutes / 60), 'hour'] : [Math.round(minutes / 1440), 'day'];

    return `${count} ${unit}${count === 1 ? '' : 's'}`;
}

const ago = (iso: string, now: number): string => `${timeBetween(Date.parse(iso), now)} ago`;

export function sizeText(gigabytes: number | null): string {
    return gigabytes === null ? 'No limit' : `Up to ${gigabytes.toLocaleString('en-US')} GB`;
}

/** What a repository's dataset is doing now, in words. */
export function datasetStatus(dataset: RepositoryDataset, now: number): DatasetStatus {
    const kept = dataset.dataAt === null ? 'Sandboxes start without the data until then.' : `Sandboxes keep the data from ${ago(dataset.dataAt, now)}.`;
    const isNextDue = dataset.nextCheckAt === null || Date.parse(dataset.nextCheckAt) <= now;
    const next = isNextDue ? 'within a minute' : `in ${timeBetween(now, Date.parse(dataset.nextCheckAt ?? ''))}`;
    const status = (tone: DatasetTone, label: string, title: string, text: string, canUpdate = false): DatasetStatus => ({ tone, label, title, text, canUpdate });

    switch (dataset.state) {
        case 'none': return status('idle', 'None', 'No dataset', '');
        case 'removed': return status('idle', 'Removed', 'The repository no longer has a dataset', `Its data block is gone from .yak/config.yml, so Yak downloads nothing. ${dataset.dataAt === null ? '' : kept}`.trim());
        case 'blocked': return status('fail', 'Blocked', 'Yak cannot use this dataset', dataset.reason ?? '');
        case 'approval': return status('warn', 'Needs approval', 'Waiting for approval', 'Yak downloads nothing until an admin approves what the repository asks for.');
        case 'changed': return status('warn', 'Needs approval', 'The dataset asks for something new', `Updates wait until an admin approves the change. ${kept}`);
        case 'off': return status('idle', 'Off', 'Updates are off', dataset.dataAt === null ? 'Yak downloads nothing. Approve the dataset to turn it on.' : `${kept} Approve the dataset to turn updates on again.`);
        case 'updating': return status('info', 'Updating', 'Downloading now', dataset.dataAt === null ? 'This is the first download. Sandboxes start without the data until it ends.' : `${kept} The new data follows when the download ends.`);
        case 'missing_login': return status('warn', 'Missing login', 'A login has no value', `Updates wait, and go on within a minute after an admin adds it. ${kept}`);
        case 'paused': return status('warn', 'Paused', 'Updates are paused', `${dataset.reason ?? ''} ${kept}`.trim(), true);
        case 'failed': return status('fail', 'Failed', dataset.failedAttempts > 1 ? `The last ${dataset.failedAttempts} downloads failed` : 'The last download failed', `${dataset.reason ?? ''} Yak tries again ${next}. ${kept}`.trim(), true);
        case 'queued': return status('info', 'Queued', 'The first download starts soon', 'It starts within a minute. Sandboxes start without the data until it ends.');
        case 'ready': return status('ok', 'Up to date', 'Up to date', `${dataset.checkedAt === null ? '' : `Checked ${ago(dataset.checkedAt, now)}. `}Yak looks for new data ${next}.`, true);
    }
}
