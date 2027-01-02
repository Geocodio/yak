import { threadIdOfUrl } from '@/components/shell/threadUrl';
import { usePage } from '@inertiajs/react';
import { cn, useBrandFavicon } from '@geocodio/console-ui';
import type { ReactNode } from 'react';
import { AskStage } from '@/ask/AskStage';
import { ConnectAccountBanners } from '@/components/async/ConnectAccountBanners';
import { useLiveProps } from '@/components/async/useLiveProps';
import { AppCommandPalette } from '@/components/AppCommandPalette';
import { EmbedBridge } from '@/embed/EmbedBridge';
import { Toasts } from '@/components/Toasts';
import { MobileNavSheet } from '@/components/MobileNavSheet';
import { MobileTabBar } from '@/components/MobileTabBar';
import { MobileNavToggle } from '@/components/shell/MobileNavToggle';
import { NewVersionCard } from '@/components/shell/NewVersionCard';
import { OpenInMacApp } from '@/components/shell/OpenInMacApp';
import { UpdateStrip } from '@/components/shell/UpdateStrip';
import { WhatsNewCard } from '@/components/shell/WhatsNewCard';
import { SetupBar } from '@/components/setup/SetupBar';
import { useMarkThreadSeen } from '@/components/shell/useMarkThreadSeen';
import { isPanelFrameUrl } from '@/threads/dock/panelFrame';
import { ownPane } from '@/threads/window/paneWindow';
import { PaneWindowGone } from '@/threads/window/PaneWindowParts';
import { LookBar } from '@/look/LookBar';
import { Sidebar } from '@/components/Sidebar';
import { LinearTicketsDrawer } from '@/components/start/linear/LinearTicketsDrawer';
import { NewThreadDialogHost } from '@/components/threads/start/NewThreadDialogHost';
import { YAK_ACTIVITY_PIP, YAK_BRAND_COLOR, YAK_MARK } from '@/lib/brand';
import type { SharedProps } from '@/types/shared';

/** A thread page inside the frame of the side panel: the page alone, with its own header, no sidebar. */
function PanelFrameShell({ url, children }: { url: string; children: ReactNode }) {
    useMarkThreadSeen(url);

    return (
        <div className="flex h-dvh w-full flex-col bg-app" data-testid="panel-frame-shell">
            {children}
            <Toasts />
        </div>
    );
}

export function AppLayout({ children }: { children: ReactNode }) {
    const { props, url } = usePage<SharedProps>();
    const isThreadPage = threadIdOfUrl(url) !== null;
    const askPersonId = props.hasAsk === true ? (props.auth.user?.id ?? null) : null;
    const activeTaskCount = props.nav?.activeTaskCount ?? 0;
    // On a phone, and on a thread page below `lg`, toasts sit at the top, clear of the composer and the tab bar, whatever
    // their height. Elsewhere up to `lg` they sit above the tab bar.
    const toastOffset = isThreadPage
        ? 'max-lg:top-[calc(1rem+env(safe-area-inset-top))] max-lg:bottom-auto'
        : 'max-sm:top-[calc(1rem+env(safe-area-inset-top))] max-sm:bottom-auto sm:max-lg:bottom-[calc(4.25rem+env(safe-area-inset-bottom))]';

    // Below `lg` the tab bar or a thread's tools row sits at the bottom, and on a thread page the composer spans the
    // conversation column; below `sm` the card is at the top.
    const newVersionOffset = isThreadPage ? 'sm:max-lg:bottom-[calc(15rem+env(safe-area-inset-bottom))] lg:bottom-[10.5rem]' : 'sm:max-lg:bottom-[calc(4.25rem+env(safe-area-inset-bottom))]';

    // The tab favicon wears a pip while tasks are running, so a backgrounded
    // Yak tab still says whether anything is in flight.
    useBrandFavicon(YAK_MARK, YAK_BRAND_COLOR, { pip: activeTaskCount > 0 ? YAK_ACTIVITY_PIP : null });

    // The number on Reviews follows GitHub. The list itself listens on the same channel while it is open, and a thread
    // page is too heavy to reload for a number: it shows the new one on the next visit.
    const userId = props.embed === null ? (props.auth.user?.id ?? null) : null;
    useLiveProps({ channel: userId === null || isThreadPage || url.split(/[?#]/)[0] === '/reviews' ? null : `user.${userId}`, props: ['reviewCount'], isWaiting: false, isNamedOnly: true, event: 'pull-requests.changed' });

    // The phone's web view draws the page alone: its drawer, tabs and sheets are native.
    if (props.embed !== null) {
        return (
            <div className="flex h-dvh w-full flex-col bg-app" data-testid="embed-shell">
                {children}
                <EmbedBridge />
                <Toasts />
                <NewVersionCard />
            </div>
        );
    }

    // The window of a pane is no visit of the thread: it does not mark the thread as read.
    if (ownPane() !== null) {
        return (
            <div className="flex h-dvh w-full flex-col bg-app pt-[env(safe-area-inset-top)] pb-[env(safe-area-inset-bottom)]" data-testid="pane-window-shell">
                {isThreadPage ? children : <PaneWindowGone />}
                <Toasts />
                <NewVersionCard />
            </div>
        );
    }

    if (isThreadPage && isPanelFrameUrl(url)) {
        return <PanelFrameShell url={url}>{children}</PanelFrameShell>;
    }

    // Below `lg` there is no app bar: each page's own header is the top row,
    // and the content column pads itself clear of the status bar when Yak
    // runs from the home screen under `viewport-fit=cover`. From `lg` the
    // sidebar clears the left edge, where a phone on its side has its camera, and the content column the right one.
    const shell = (
        <div className={cn('flex w-full flex-col lg:flex-row', askPersonId === null ? 'h-dvh' : 'h-full')} data-testid="app-shell">
            <Sidebar />
            <div className="relative flex min-h-0 min-w-0 flex-1 flex-col bg-app pt-[env(safe-area-inset-top)] lg:pr-[env(safe-area-inset-right)] lg:pb-[env(safe-area-inset-bottom)]" data-testid="app-content">
                <UpdateStrip />
                <SetupBar />
                <ConnectAccountBanners />
                {/* The navigation button lies over the header of the thread, so it stays in that row below any bar above. */}
                <div className={cn('relative flex min-h-0 flex-1 flex-col', isThreadPage && 'max-lg:[&>header]:pl-12')}>
                    {isThreadPage && <MobileNavToggle />}
                    {children}
                </div>
                <LookBar />
                <LinearTicketsDrawer />
            </div>
            <MobileTabBar />
            <MobileNavSheet />
            <AppCommandPalette />
            <NewThreadDialogHost />
            <Toasts className={toastOffset} />
            <NewVersionCard className={newVersionOffset} />
            <WhatsNewCard />
            <OpenInMacApp />
        </div>
    );

    return askPersonId === null ? shell : <AskStage userId={askPersonId}>{shell}</AskStage>;
}
