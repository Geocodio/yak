import { Head, router } from '@inertiajs/react';
import { DESKTOP_SESSION_NOTICE } from '@/lib/desktopSession';
import { Button } from '@geocodio/console-ui';
import { AlertTriangle, Bell, Share, Smartphone } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { Card } from '@/components/accounts/AccountsSection';
import { BlockedHelp } from '@/components/settings/notifications/BlockedHelp';
import { DeviceList } from '@/components/settings/notifications/DeviceList';
import { DustSetting } from '@/components/settings/notifications/DustSetting';
import { EventToggles } from '@/components/settings/notifications/EventToggles';
import { InstallCard } from '@/components/settings/notifications/InstallCard';
import { IosSteps } from '@/components/settings/notifications/IosSteps';
import { phoneApp } from '@/lib/phoneApp';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsLayout } from '@/layouts/SettingsLayout';
import { usePlatform } from '@/pwa/usePlatform';
import { usePushDevice } from '@/pwa/usePushDevice';
import { notifications } from '@/routes/settings';
import type { NotificationSettings } from '@/types/notifications';
import type { PageProps } from '@/types/shared';
import { Fold } from '@/components/Fold';

type Props = PageProps<NotificationSettings>;

const Intro = ({ children }: { children: ReactNode }) => <p className="mt-1 max-w-[600px] text-[12.5px] leading-relaxed text-muted">{children}</p>;

function deviceLabel(isStandalone: boolean): string {
    const agent = navigator.userAgent;
    const browser = /Edg\//.test(agent) ? 'Edge' : /Firefox/.test(agent) ? 'Firefox' : /Chrome/.test(agent) ? 'Chrome' : /Safari/.test(agent) ? 'Safari' : 'Browser';
    const system = /iPhone/.test(agent) ? 'iPhone' : /iPad/.test(agent) ? 'iPad' : /Android/.test(agent) ? 'Android' : /Mac/.test(agent) ? 'macOS' : /Windows/.test(agent) ? 'Windows' : /Linux/.test(agent) ? 'Linux' : '';

    if (isStandalone) {
        return `${system === '' ? browser : system}, installed app`;
    }

    return system === '' ? browser : `${browser} on ${system}`;
}

export default function Notifications({ events, devices, vapidPublicKey, isIosSupported, isDesktopSession, dustAfterDays = 7 }: Props) {
    const platform = usePlatform();
    const push = usePushDevice(vapidPublicKey);
    const [showIosSteps, setShowIosSteps] = useState(false);
    const [subscribeError, setSubscribeError] = useState<string | null>(null);

    const hasCurrentDevice = devices.some((device) => device.isCurrent);

    // The server marks the current device from the endpoint this browser holds.
    useEffect(() => {
        if (push.endpoint !== null && !hasCurrentDevice && devices.length > 0 && !window.location.search.includes('endpoint=')) {
            router.get(notifications.url({ query: { endpoint: push.endpoint } }), {}, { only: ['devices'], replace: true, preserveState: true, preserveScroll: true });
        }
    }, [push.endpoint, hasCurrentDevice, devices.length]);

    // In the iPhone app, push belongs to the app: a web view has no push of its own to turn on.
    const app = phoneApp();
    const isIosGate = platform.isIos && !platform.isStandalone;
    const isBlocked = platform.permission === 'denied';
    const isUnconfigured = vapidPublicKey === null;
    const isGated = isIosGate || isBlocked || isUnconfigured || !platform.isPushSupported;
    const showEnable = app === null && !isGated && !hasCurrentDevice;

    const enable = async () => {
        setSubscribeError(null);
        const result = await push.subscribe(deviceLabel(platform.isStandalone));
        platform.refresh();

        if (result === 'failed' || result === 'unsupported') {
            setSubscribeError('Yak could not turn on notifications in this browser. Try again, or use another browser.');
        }
    };

    return (
        <>
            <Head title="Notifications" />

            <div id="push-heading" className="flex flex-col gap-6">
                {app !== null && (
                    <Card className="p-4" data-testid="gate-app">
                        <div className="flex gap-3">
                            <span className="grid size-9 shrink-0 place-items-center rounded-pill bg-info-soft text-info" aria-hidden="true"><Smartphone size={17} /></span>
                            <div className="min-w-0">
                                <h4 className="text-[13.5px] font-semibold">The Yak app sends the notifications on this phone</h4>
                                <p className="mt-1 text-[12.5px] leading-relaxed text-muted">Turn them on or off in the app's own settings. What you choose below counts for all your devices.</p>
                                <div className="mt-3"><Button variant="primary" onClick={() => app.post({ type: 'openSettings' })} data-testid="open-app-settings">Open app settings</Button></div>
                            </div>
                        </div>
                    </Card>
                )}

                {app === null && isUnconfigured && (
                    <Card className="p-4" data-testid="gate-unconfigured">
                        <div className="flex gap-3">
                            <span className="grid size-9 shrink-0 place-items-center rounded-pill bg-warn-soft text-warn" aria-hidden="true"><AlertTriangle size={17} /></span>
                            <div className="min-w-0">
                                <h4 className="text-[13.5px] font-semibold">Push is not set up on this server</h4>
                                <p className="mt-1 text-[12.5px] leading-relaxed text-muted">Whoever runs Yak can set it up with <code className="font-mono whitespace-nowrap">php artisan webpush:vapid</code>. Slack and email still reach you.</p>
                            </div>
                        </div>
                    </Card>
                )}

                {app === null && !isUnconfigured && isIosGate && (isIosSupported ? (
                    <Card className="p-4" data-testid="gate-ios">
                        <div className="flex gap-3">
                            <span className="grid size-9 shrink-0 place-items-center rounded-pill bg-info-soft text-info" aria-hidden="true"><Smartphone size={17} /></span>
                            <div className="min-w-0">
                                <h4 className="text-[13.5px] font-semibold">iPhone only allows push from an installed app</h4>
                                <p className="mt-1 text-[12.5px] leading-relaxed text-muted">Safari tabs cannot receive notifications on iOS. Add Yak to your Home Screen, open it from there, and come back to this page to turn notifications on. It takes about 20 seconds.</p>
                                <div className="mt-3"><Button variant="primary" icon={<Share size={13} />} onClick={() => setShowIosSteps(true)}>Show me how</Button></div>
                            </div>
                        </div>
                    </Card>
                ) : <IosSteps isSupported={false} />)}

                {app === null && !isUnconfigured && !isIosGate && isBlocked && <BlockedHelp onCheckAgain={() => window.location.reload()} />}

                {showEnable && isDesktopSession && (
                    <Card className="p-5 text-center" data-testid="gate-off">
                        <p className="text-[12.5px] text-muted" data-testid="desktop-notice">{DESKTOP_SESSION_NOTICE}</p>
                    </Card>
                )}

                {showEnable && !isDesktopSession && (
                    <Card className="p-5 text-center" data-testid="gate-off">
                        <span className="mx-auto grid size-11 place-items-center rounded-pill bg-brand-soft text-brand" aria-hidden="true"><Bell size={20} /></span>
                        <h4 className="mt-3 text-[14px] font-semibold">Turn on notifications on this device</h4>
                        <p className="mx-auto mt-1 max-w-[440px] text-[12.5px] leading-relaxed text-muted">Your browser asks for permission first.</p>
                        {subscribeError !== null && <p role="alert" className="mt-2 text-[12.5px] text-fail">{subscribeError}</p>}
                        <Button className="mt-4" variant="primary" icon={<Bell size={14} />} onClick={() => void enable()} data-testid="enable-push">Turn on for this device</Button>
                    </Card>
                )}

                <section className="flex flex-col gap-3" aria-labelledby="events-heading">
                    <div>
                        <h3 id="events-heading" className="text-[14px] font-semibold">What to push</h3>
                        <Intro>For all your devices.</Intro>
                    </div>
                    <EventToggles events={events} isDisabled={false} />
                    <DustSetting days={dustAfterDays} />
                </section>

                {devices.length > 0 && (
                    <section className="flex flex-col gap-3" aria-labelledby="devices-heading">
                        <div>
                            <h3 id="devices-heading" className="text-[14px] font-semibold">Your devices</h3>
                            <Intro>Switch one off to pause it, or remove it.</Intro>
                        </div>
                        <DeviceList devices={devices} />
                    </section>
                )}

                {app === null && <section id="install-section" className="flex scroll-mt-4 flex-col gap-4 border-t border-hair pt-6" aria-label="Install the app">
                    <div>
                        <h3 className="text-[14px] font-semibold">Install Yak as an app</h3>
                        <Intro>It opens in its own window with its own icon. iPhone and iPad need this for notifications.</Intro>
                    </div>
                    <Fold isOpen={showIosSteps || (platform.isIos && !platform.isStandalone)}><IosSteps isSupported={isIosSupported} /></Fold>
                    {platform.isIos && <a href="#ios-steps-heading" className="text-[12.5px] text-accent-text hover:underline" data-testid="ios-why-link">Why iOS needs this</a>}
                    <InstallCard isStandalone={platform.isStandalone} isIos={platform.isIos} onShowIosSteps={() => setShowIosSteps(true)} />
                </section>}
            </div>
        </>
    );
}

Notifications.layout = (page: ReactNode) => <AppLayout><SettingsLayout slug="notifications">{page}</SettingsLayout></AppLayout>;
