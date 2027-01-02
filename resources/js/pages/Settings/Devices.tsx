import { Deferred, Head, Link, router } from '@inertiajs/react';
import { Badge, Button, ConfirmDialog, EmptyState, Skeleton, StatusPill } from '@geocodio/console-ui';
import { AlertTriangle, Check, Download, Laptop, LaptopMinimal, Monitor, Plus, RefreshCw, Smartphone, Trash2 } from 'lucide-react';
import { useCallback, useEffect, useState, type ReactNode } from 'react';
import { Card } from '@/components/accounts/AccountsSection';
import { DESKTOP_SESSION_NOTICE } from '@/lib/desktopSession';
import { AddPhoneDialog } from '@/components/settings/AddPhoneDialog';
import { AddComputerCard } from '@/components/settings/devices/AddComputerCard';
import { OpenLinksCard } from '@/components/settings/devices/OpenLinksCard';
import { systemLabel } from '@/components/settings/devices/systemLabel';
import { useDocsUrl } from '@/lib/docsUrl';
import { isMacBrowser } from '@/lib/openInMacApp';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsLayout } from '@/layouts/SettingsLayout';
import { destroy } from '@/routes/settings/devices';
import { show as showThread } from '@/routes/threads';
import type { Device, DeviceKind } from '@/types/devices';
import type { PageProps } from '@/types/shared';

type Props = PageProps<{
    devices?: Device[];
    /** The Yak for Mac download, set by the install; null when it has none. */
    macDownloadUrl: string | null;
}>;

const FOCUS = 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';

function relative(iso: string): string {
    const days = Math.round((new Date(iso).getTime() - Date.now()) / 86_400_000);
    const formatter = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });

    if (Math.abs(days) >= 1) {
        return formatter.format(days, 'day');
    }

    const minutes = Math.round((new Date(iso).getTime() - Date.now()) / 60_000);

    return Math.abs(minutes) < 1 ? 'just now' : Math.abs(minutes) < 60 ? formatter.format(minutes, 'minute') : formatter.format(Math.round(minutes / 60), 'hour');
}

function shortDate(iso: string): string {
    return new Date(iso).toLocaleDateString('en', { month: 'short', day: 'numeric', year: 'numeric' });
}

function LoadingRows() {
    return (
        <Card className="divide-y divide-hair" role="status" aria-busy="true" aria-label="Loading devices" data-testid="devices-loading">
            {[0, 1].map((index) => (
                <div key={index} className="flex items-center gap-3 px-4 py-3.5">
                    <Skeleton className="size-8 rounded-control" />
                    <div className="flex flex-1 flex-col gap-2"><Skeleton className="h-3.5 w-40" /><Skeleton className="h-3 w-64 max-w-full" /></div>
                    <Skeleton className="h-8 w-20" />
                </div>
            ))}
        </Card>
    );
}

function EmptyDevices({ isDesktopSession, macDownloadUrl }: { isDesktopSession?: boolean; macDownloadUrl?: string | null }) {
    const guideUrl = useDocsUrl('teleport/');

    return (
        <div className="content-enter flex flex-col gap-4" data-testid="no-devices">
            <Card className="p-8">
                <EmptyState
                    icon={<Monitor size={18} />}
                    title="No devices paired"
                    body="Pair a phone to follow your threads from it, or a computer to teleport threads between it and Yak. Until then threads you start on Yak stay on Yak."
                    action={<a href={guideUrl} target="_blank" rel="noreferrer" className={`rounded-[3px] text-[12.5px] text-accent-text hover:underline ${FOCUS}`}>How teleport works</a>}
                />
            </Card>
            {!isDesktopSession && <AddComputerCard heading="Pair your first computer" />}
            {!isDesktopSession && macDownloadUrl && <MacDownloadCard url={macDownloadUrl} />}
        </div>
    );
}

const ICONS: Record<DeviceKind, ReactNode> = {
    computer: <Monitor size={15} aria-hidden="true" />,
    phone: <Smartphone size={15} aria-hidden="true" />,
    mac: <Laptop size={15} aria-hidden="true" />,
};

const NOUNS: Record<DeviceKind, string> = { computer: 'computer', phone: 'phone', mac: 'Mac' };

function DeviceRow({ device, onRevoke }: { device: Device; onRevoke: (device: Device) => void }) {
    const owned = device.owned_threads[0];
    const isComputer = device.kind === 'computer';
    const detail = !isComputer
        ? [device.model, device.os ? (device.kind === 'mac' ? `macOS ${device.os}` : device.os) : null, device.app_version ? `Yak app ${device.app_version}` : 'Yak app'].filter(Boolean).join(' \u00b7 ')
        : `${systemLabel(device.os ?? '', device.arch ?? '')} \u00b7 ${device.cli_version ? `yak ${device.cli_version}` : 'yak'}`;
    const showLastSeen = device.last_seen_at !== null && device.last_seen_at !== device.last_teleport?.at;

    return (
        <li className="flex flex-wrap items-start gap-3 px-4 py-3.5" data-testid="device-row">
            <span className="grid size-8 shrink-0 place-items-center rounded-control bg-brand-soft text-brand">{ICONS[device.kind]}</span>
            <div className="flex min-w-0 flex-1 flex-col gap-1">
                <div className="flex flex-wrap items-center gap-2">
                    <span className="text-[13.5px] font-medium">{device.name}</span>
                    {owned && <Badge tone="accent">Has the thread &ldquo;{owned.title}&rdquo;</Badge>}
                    {device.is_stale && <StatusPill tone="warn" label={`Not used in ${device.stale_days} days`} />}
                </div>
                <p className="text-[12px] text-muted">{detail} &middot; paired {shortDate(device.paired_at)}</p>
                {!isComputer
                    ? device.last_seen_at && <p className="text-[12px] text-muted">Last seen {relative(device.last_seen_at)}</p>
                    : (
                        <p className="text-[12px] text-muted">
                            {device.last_teleport
                                ? <>Last teleport {relative(device.last_teleport.at)}: <Link href={showThread.url(device.last_teleport.thread_id)} className={`rounded-[3px] text-accent-text hover:underline ${FOCUS}`}>{device.last_teleport.title}</Link></>
                                : 'Never teleported'}
                            {showLastSeen && device.last_seen_at && <> &middot; last seen {relative(device.last_seen_at)}</>}
                        </p>
                    )}
                {device.is_stale && isComputer && <p className="text-[12px] text-warn" data-testid="device-stale-hint">Not used in {device.stale_days} days. Revoke it if this {device.kind} is gone.</p>}
            </div>
            <Button variant="secondary" icon={<Trash2 size={13} />} onClick={() => onRevoke(device)} data-testid="device-revoke">Revoke</Button>
        </li>
    );
}

function MacDownloadCard({ url }: { url: string }) {
    return (
        <Card className="flex flex-wrap items-center gap-3 px-4 py-3.5" data-testid="mac-download">
            <span className="grid size-8 shrink-0 place-items-center rounded-control bg-brand-soft text-brand"><LaptopMinimal size={15} aria-hidden="true" /></span>
            <div className="flex min-w-0 flex-1 flex-col gap-1">
                <h4 className="text-[14px] font-semibold">Yak for Mac</h4>
                <p className="text-[12px] text-muted">macOS 15 or later &middot; Apple silicon</p>
            </div>
            <a href={url} download className={`inline-flex h-8 items-center gap-1.5 rounded-control border border-hair-strong bg-panel px-3.5 text-[13px] text-body shadow-card hover:bg-panel-2 ${FOCUS}`} data-testid="mac-download-link"><Download size={13} aria-hidden="true" />Download</a>
        </Card>
    );
}

function revokeBody(device: Device | null): ReactNode {
    if (device === null) {
        return '';
    }

    if (device.kind === 'phone') {
        return <>This phone can no longer use Yak. Its token stops working at once. You can pair it again from the Yak app.</>;
    }

    if (device.kind === 'mac') {
        return <>This Mac can no longer use Yak. Its token stops working at once. You can sign in again from the Yak app.</>;
    }

    const hidden = device.hidden_thread_count;
    const hiddenThreads = hidden === 0 ? [] : [hidden === 1 ? 'a thread that you can no longer open' : `${hidden} threads that you can no longer open`];
    const [first, ...others] = [...device.owned_threads.map((thread) => `the thread \u201c${thread.title}\u201d`), ...hiddenThreads];

    if (first) {
        return <>This computer has {first} right now.{others.length > 0 && <> Also: {others.join(', ')}.</>} {device.owned_threads.length + hidden > 1 ? 'Each one returns' : 'It returns'} to Yak as it was when it left. Work done on the computer since then stays in that Claude Code session, which becomes a normal local session again, and the thread cannot be teleported from it. To bring that work to Yak, pair the computer again and run <code className="font-mono">yak teleport</code> to start a new thread from the branch. The token stops working at once.</>;
    }

    return <>This computer can no longer teleport. Its token stops working at once, and a teleport in progress there stops with a message that says so. You can pair it again with <code className="font-mono">yak login</code>.</>;
}

export default function Devices({ devices, isDesktopSession, macDownloadUrl }: Props) {
    const [revoking, setRevoking] = useState<Device | null>(null);
    const [isBusy, setIsBusy] = useState(false);
    const [revoked, setRevoked] = useState<Device | null>(null);
    const [didLoadFail, setDidLoadFail] = useState(false);
    const [isAddingPhone, setIsAddingPhone] = useState(false);
    const [pairedName, setPairedName] = useState<string | null>(null);
    const handlePhonePaired = useCallback((device: Device) => {
        setIsAddingPhone(false);
        setPairedName(device.name);
        router.reload({ only: ['devices'] });
    }, []);

    useEffect(() => {
        const fail = () => setDidLoadFail(true);
        const offs = [router.on('httpException', fail), router.on('networkError', fail)];

        return () => offs.forEach((off) => off());
    }, []);

    const retry = () => {
        setDidLoadFail(false);
        router.reload({ only: ['devices'] });
    };

    const confirmRevoke = () => {
        if (revoking === null) {
            return;
        }

        const target = revoking;
        setIsBusy(true);
        router.delete(destroy.url(target.id), {
            preserveScroll: true,
            onSuccess: () => {
                setRevoked(target);
                setRevoking(null);
            },
            onFinish: () => setIsBusy(false),
        });
    };

    const failedCard = (
        <Card className="p-8" data-testid="devices-load-failed">
            <EmptyState icon={<AlertTriangle size={18} />} title="Could not load your devices" body="Yak could not reach its server, so your list may be out of date. Nothing was changed. Try again in a moment." action={<Button variant="secondary" icon={<RefreshCw size={13} />} onClick={retry}>Try again</Button>} />
        </Card>
    );

    return (
        <>
            <Head title="Devices" />

            <div className="flex flex-col gap-6">
                {pairedName !== null && (
                    <div role="status" className="flex items-start gap-2 rounded-card border border-hair bg-ok-soft px-4 py-3 text-[13px]" data-testid="phone-paired-banner">
                        <Check size={15} className="mt-0.5 shrink-0 text-ok" aria-hidden="true" />
                        <p>{pairedName} is paired. It is in the list below.</p>
                    </div>
                )}

                {revoked !== null && (
                    <div role="status" className="flex items-start gap-2 rounded-card border border-hair bg-ok-soft px-4 py-3 text-[13px]" data-testid="device-revoked-banner">
                        <Check size={15} className="mt-0.5 shrink-0 text-ok" aria-hidden="true" />
                        <p>Revoked {revoked.name}. Its token stopped working right away. {revoked.kind === 'phone' ? 'To use that phone again, pair it again from the Yak app.' : revoked.kind === 'mac' ? 'To use that Mac again, sign in from the Yak app.' : <>To use that computer again, run <code className="font-mono">yak login</code> on it.</>}</p>
                    </div>
                )}

                <section className="flex flex-col gap-3" aria-labelledby="devices-heading">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h3 id="devices-heading" className="text-[14px] font-semibold">Paired devices</h3>
                        {isDesktopSession
                            ? <p className="max-w-[300px] text-[12.5px] text-muted" data-testid="desktop-notice">{DESKTOP_SESSION_NOTICE}</p>
                            : <Button variant="secondary" icon={<Plus size={13} />} onClick={() => { setPairedName(null); setIsAddingPhone(true); }} data-testid="add-phone">Add a phone</Button>}
                    </div>
                    {didLoadFail && devices === undefined ? failedCard : (
                        <Deferred data="devices" fallback={<LoadingRows />}>
                            {devices && devices.length > 0
                                ? (
                                    <div className="content-enter flex flex-col gap-4">
                                        <Card><ul className="divide-y divide-hair">{devices.map((device) => <DeviceRow key={device.id} device={device} onRevoke={setRevoking} />)}</ul></Card>
                                        {!isDesktopSession && <AddComputerCard heading="Add a computer" />}
                                        {!isDesktopSession && macDownloadUrl && <MacDownloadCard url={macDownloadUrl} />}
                                        {!isDesktopSession && devices.some((device) => device.kind === 'mac') && isMacBrowser(navigator.userAgent) && <OpenLinksCard />}
                                    </div>
                                )
                                : <EmptyDevices isDesktopSession={isDesktopSession} macDownloadUrl={macDownloadUrl} />}
                        </Deferred>
                    )}
                </section>
            </div>

            {isAddingPhone && <AddPhoneDialog onClose={() => setIsAddingPhone(false)} onPaired={handlePhonePaired} />}

            <ConfirmDialog
                open={revoking !== null}
                onOpenChange={(open) => !open && setRevoking(null)}
                title={`Revoke ${revoking?.name ?? ''}?`}
                body={revokeBody(revoking)}
                confirmLabel={`Revoke ${revoking === null ? 'device' : NOUNS[revoking.kind]}`}
                confirmTestId="device-revoke-confirm"
                busy={isBusy}
                onConfirm={confirmRevoke}
            />
        </>
    );
}

Devices.layout = (page: ReactNode) => <AppLayout><SettingsLayout slug="devices">{page}</SettingsLayout></AppLayout>;
