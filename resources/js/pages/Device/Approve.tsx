import { Head, Link, router, usePage } from '@inertiajs/react';
import { LookBar } from '@/look/LookBar';
import { BrandMarkIcon, Button, TextInput, cn } from '@geocodio/console-ui';
import { Check, Laptop, Monitor, ShieldAlert, Smartphone, TimerOff } from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { systemLabel } from '@/components/settings/devices/systemLabel';
import { DESKTOP_SESSION_NOTICE } from '@/lib/desktopSession';
import { useDocsUrl } from '@/lib/docsUrl';
import { YAK_MARK } from '@/lib/brand';
import { approve, deny, show } from '@/routes/device';
import { devices } from '@/routes/settings';
import type { DeviceApproval, DeviceKind } from '@/types/devices';

/** Every text that depends on what is connecting. A new kind is a type error here until it has its texts. */
const TEXTS: Record<DeviceKind, {
    noun: string;
    title: string;
    icon: ReactNode;
    confirmHeading: (name: string | null) => string;
    confirmLine: string;
    approvalNote: string;
    approveButton: string;
    approvedHeading: string;
    approvedLine: ReactNode;
    devicesLink: string;
    denied: ReactNode;
    expired: ReactNode;
    footer: string;
}> = {
    computer: {
        noun: 'computer',
        title: 'Connect a computer',
        icon: <Monitor size={20} />,
        confirmHeading: () => 'Connect this computer to Yak?',
        confirmLine: 'Check that this code is the one in your terminal.',
        approvalNote: 'Approving lets this computer teleport your threads to and from Yak, as you. You can revoke it any time in Settings, Devices.',
        approveButton: 'Approve this computer',
        approvedHeading: 'Computer connected',
        approvedLine: <>Go back to your terminal. <code className="font-mono text-[12px]">yak login</code> finishes by itself, and you can close this tab.</>,
        devicesLink: 'See your computers',
        denied: <>The request was denied and that code no longer works. If you did not run <code className="font-mono text-[12px]">yak login</code>, someone may have typed your code by guessing. Nothing on your account changed.</>,
        expired: <>Codes work for 10 minutes. Run <code className="rounded-[4px] bg-panel-2 px-1 py-px font-mono text-[12px] text-body">yak login</code> in your terminal again and use the new code.</>,
        footer: 'Only approve a code you just saw in your own terminal.',
    },
    phone: {
        noun: 'phone',
        title: 'Connect a phone',
        icon: <Smartphone size={20} />,
        confirmHeading: (name) => `Connect ${name ?? 'this phone'} to Yak?`,
        confirmLine: 'Check that this code is the one in the Yak app.',
        approvalNote: 'Approving gives this phone the same access to Yak as you have in this browser. You can revoke it any time in Settings, Devices.',
        approveButton: 'Approve this phone',
        approvedHeading: 'Phone connected',
        approvedLine: 'Go back to the Yak app. It finishes by itself, and you can close this tab.',
        devicesLink: 'See your devices',
        denied: 'The request was denied and that code no longer works. If you did not start signing in from the Yak app, someone may have typed your code by guessing. Nothing on your account changed.',
        expired: 'Codes work for 10 minutes. Start signing in again in the Yak app and use the new code.',
        footer: 'Only approve a code you just saw in the Yak app.',
    },
    mac: {
        noun: 'Mac',
        title: 'Connect a Mac',
        icon: <Laptop size={20} />,
        confirmHeading: (name) => `Connect ${name ?? 'this Mac'} to Yak?`,
        confirmLine: 'Check that this code is the one in the Yak app.',
        approvalNote: 'Approving gives this Mac the same access to Yak as you have in this browser. You can revoke it any time in Settings, Devices.',
        approveButton: 'Approve this Mac',
        approvedHeading: 'Mac connected',
        approvedLine: 'Go back to the Yak app. It finishes by itself, and you can close this tab.',
        devicesLink: 'See your devices',
        denied: 'The request was denied and that code no longer works. If you did not start signing in from the Yak app, someone may have typed your code by guessing. Nothing on your account changed.',
        expired: 'Codes work for 10 minutes. Start signing in again in the Yak app and use the new code.',
        footer: 'Only approve a code you just saw in the Yak app.',
    },
};

function deviceSystem({ os, arch, kind }: Pick<DeviceApproval, 'os' | 'arch' | 'kind'>): string {
    if (kind === 'phone') {
        return os === null ? 'Unknown' : os;
    }

    if (kind === 'mac') {
        return os === null ? 'Unknown' : `macOS ${os}`;
    }

    return os === null || arch === null ? 'Unknown' : systemLabel(os, arch);
}

function askedLabel(requestedAt: string | null): string {
    if (requestedAt === null) {
        return 'Unknown';
    }

    const minutes = Math.round((Date.now() - new Date(requestedAt).getTime()) / 60000);

    return minutes < 1 ? 'Just now' : `${minutes} min ago`;
}

function Facts({ device }: { device: DeviceApproval }) {
    const rows: [string, string][] = [
        ['Name', device.name ?? 'Unknown'],
        ['System', deviceSystem(device)],
        ...(device.kind !== 'computer' && device.model !== null ? [['Model', device.model] as [string, string]] : []),
        device.kind !== 'computer'
            ? ['App', device.app_version === null ? 'Yak' : `Yak ${device.app_version}`]
            : ['Plugin', device.cli_version === null ? 'yak' : `yak ${device.cli_version}`],
        ['Asked', askedLabel(device.requested_at)],
    ];

    return (
        <>
            <p className="mb-1.5 text-[12px] text-muted">Reported by the {TEXTS[device.kind].noun}, so it is only a hint. The code is what proves it is yours.</p>
            <dl className="grid grid-cols-[88px_1fr] items-center gap-x-3 gap-y-1.5 text-[13px]">
                {rows.map(([key, value]) => <div key={key} className="contents"><dt className="text-muted">{key}</dt><dd className="min-w-0">{value}</dd></div>)}
            </dl>
        </>
    );
}

function Icon({ tone, children }: { tone: 'ok' | 'fail' | 'warn' | 'neutral'; children: ReactNode }) {
    const tones = { ok: 'bg-ok-soft text-ok', warn: 'bg-warn-soft text-warn', fail: 'bg-fail-soft text-fail', neutral: 'bg-panel-2 text-muted' };

    return <span className={cn('mx-auto mb-3 grid size-11 place-items-center rounded-pill', tones[tone])} aria-hidden="true">{children}</span>;
}

function EnterAgain({ label }: { label: string }) {
    return <div className="mt-5 flex justify-center"><Button variant="secondary" onClick={() => router.get(show.url())}>{label}</Button></div>;
}

function EnterCode({ device }: { device: DeviceApproval }) {
    const [code, setCode] = useState(device.code ?? '');
    const error = device.state === 'enter-error';
    const submit = (event: FormEvent) => {
        event.preventDefault();
        router.get(show.url(), { code });
    };

    return (
        <>
            <h1 className="text-center text-[18px] font-semibold tracking-tight" data-testid="device-state">Connect a computer</h1>
            <p className="mt-1.5 text-center text-[13px] leading-relaxed text-muted">Type the code that <code className="font-mono text-[12px]">yak login</code> shows in your terminal.</p>
            <form className="mt-5 flex flex-col gap-3" onSubmit={submit}>
                <div className="[&>*:first-child]:w-full">
                    <TextInput aria-label="Code from your terminal" aria-invalid={error} aria-describedby="code-help" className="h-11 w-full text-center font-mono text-[18px] uppercase tracking-[0.2em]" value={code} onChange={(event) => setCode(event.target.value)} placeholder="XXXX-XXXX" autoFocus />
                    <p id="code-help" className={cn('mt-1.5 text-[12px] leading-relaxed', error ? 'text-fail' : 'text-muted')}>{error ? 'That code does not match a waiting computer. Check it against your terminal, or run yak login again for a new one.' : 'Codes are 8 characters and work for 10 minutes.'}</p>
                </div>
                <Button variant="primary" type="submit" className="h-9 justify-center" disabled={code.trim().length < 8}>Continue</Button>
            </form>
        </>
    );
}

function Confirm({ device }: { device: DeviceApproval }) {
    const code = device.code ?? '';
    const texts = TEXTS[device.kind];
    const { isDesktopSession } = usePage<{ isDesktopSession?: boolean }>().props;

    return (
        <>
            <Icon tone="neutral">{texts.icon}</Icon>
            <h1 className="text-center text-[18px] font-semibold tracking-tight" data-testid="device-state">{texts.confirmHeading(device.name)}</h1>
            <p className="mt-1.5 text-center text-[13px] leading-relaxed text-muted">{texts.confirmLine}</p>
            <div className="mt-4 rounded-card bg-panel-2 py-4 text-center" aria-label={`Code ${code}`}><span className="font-mono text-[28px] font-semibold tracking-[0.18em]" data-testid="device-code">{code}</span></div>
            <div className="mt-4"><Facts device={device} /></div>
            <p className="mt-4 text-[12.5px] leading-relaxed text-muted">{texts.approvalNote}</p>
            <div className="mt-5 flex flex-col gap-2 sm:flex-row-reverse">
                {isDesktopSession
                    ? <p className="flex-1 self-center text-center text-[12.5px] leading-relaxed text-muted" data-testid="device-desktop-notice">{DESKTOP_SESSION_NOTICE}</p>
                    : <Button variant="primary" className="min-h-10 w-full justify-center sm:flex-1" data-testid="device-approve" onClick={() => router.post(approve.url(), { code })}>{texts.approveButton}</Button>}
                <Button variant="secondary" className="min-h-10 w-full justify-center sm:flex-1" data-testid="device-deny" onClick={() => router.post(deny.url(), { code })}>This is not me</Button>
            </div>
            <p className="mt-4 text-center text-[12px] text-faint">Signed in as {device.email}</p>
        </>
    );
}

function Body({ device }: { device: DeviceApproval }) {
    const firstTeleportUrl = useDocsUrl('teleport/#first-teleport');
    const texts = TEXTS[device.kind];
    switch (device.state) {
        case 'confirm':
            return <Confirm device={device} />;
        case 'approved':
            return (
                <div className="text-center">
                    <Icon tone="ok"><Check size={22} /></Icon>
                    <h1 className="text-[18px] font-semibold tracking-tight" data-testid="device-state">{texts.approvedHeading}</h1>
                    <p className="mt-1.5 text-[13px] leading-relaxed text-muted">{texts.approvedLine}</p>
                    <div className="mt-4 text-left"><Facts device={device} /></div>
                    <p className="mt-4 flex justify-center gap-4 text-[13px]">
                        <Link href={devices.url()} className="text-accent hover:underline">{texts.devicesLink}</Link>
                        {device.kind === 'computer' && <a href={firstTeleportUrl} target="_blank" rel="noreferrer" className="text-accent hover:underline">What to try first</a>}
                    </p>
                </div>
            );
        case 'denied':
            return (
                <div className="text-center">
                    <Icon tone="fail"><ShieldAlert size={20} /></Icon>
                    <h1 className="text-[18px] font-semibold tracking-tight" data-testid="device-state">Nothing was connected</h1>
                    <p className="mt-1.5 text-[13px] leading-relaxed text-muted">{texts.denied}</p>
                    {device.kind === 'computer' && <EnterAgain label="Enter a different code" />}
                </div>
            );
        case 'expired':
            return (
                <div className="text-center">
                    <Icon tone="warn"><TimerOff size={20} /></Icon>
                    <h1 className="text-[18px] font-semibold tracking-tight" data-testid="device-state">This code expired</h1>
                    <p className="mt-1.5 text-[13px] leading-relaxed text-muted">{texts.expired}</p>
                    {device.kind === 'computer' && <EnterAgain label="Enter a new code" />}
                </div>
            );
        default:
            return <EnterCode device={device} />;
    }
}

export default function Approve(device: DeviceApproval) {
    const signInUrl = useDocsUrl('teleport/#sign-in');
    const texts = TEXTS[device.kind];

    return (
        <div className="flex min-h-dvh flex-col bg-app">
            <Head title={texts.title} />
            <header className="flex h-12 shrink-0 items-center gap-2 border-b border-hair px-4"><BrandMarkIcon mark={YAK_MARK} size={22} /><span className="text-[13px] font-medium">Yak</span></header>
            <main className="flex flex-1 flex-col items-center gap-5 px-4 py-8 sm:py-14">
                <div className="w-full max-w-[420px] rounded-card border border-hair bg-panel p-5 shadow-card sm:p-6"><Body device={device} /></div>
                <p className="max-w-[420px] text-center text-[12px] leading-relaxed text-faint">{texts.footer}{device.kind === 'computer' && <> <a href={signInUrl} target="_blank" rel="noreferrer" className="underline">About device sign-in</a></>}</p>
            </main>
            <LookBar />
        </div>
    );
}
