import { threadIdOfUrl } from '@/components/shell/threadUrl';
import { usePage } from '@inertiajs/react';
import { ToastHost, useBrandFavicon } from '@geocodio/console-ui';
import type { ReactNode } from 'react';
import { AppCommandPalette } from '@/components/AppCommandPalette';
import { EmbedBridge } from '@/embed/EmbedBridge';
import { FlashToasts } from '@/components/FlashToasts';
import { MobileNavSheet } from '@/components/MobileNavSheet';
import { MobileTabBar } from '@/components/MobileTabBar';
import { MobileNavToggle } from '@/components/shell/MobileNavToggle';
import { SetupBar } from '@/components/setup/SetupBar';
import { useMarkThreadSeen } from '@/components/shell/useMarkThreadSeen';
import { isPanelFrameUrl } from '@/threads/dock/panelFrame';
import { Sidebar } from '@/components/Sidebar';
import { NewThreadDialogHost } from '@/components/threads/start/NewThreadDialogHost';
import { YAK_ACTIVITY_PIP, YAK_BRAND_COLOR, YAK_MARK } from '@/lib/brand';
import type { SharedProps } from '@/types/shared';

// Every shell is `relative overflow-clip`: an absolutely positioned element (an `sr-only`
// label, for one) in a scroll area that is not `relative` would otherwise make the document scroll.

/** A thread page inside the frame of the side panel: the page alone, with its own header, no sidebar. */
function PanelFrameShell({ url, children }: { url: string; children: ReactNode }) {
    useMarkThreadSeen(url);

    return (
        <div className="relative flex h-dvh w-full flex-col overflow-clip bg-app" data-testid="panel-frame-shell">
            {children}
            <FlashToasts />
            <ToastHost />
        </div>
    );
}

export function AppLayout({ children }: { children: ReactNode }) {
    const { props, url } = usePage<SharedProps>();
    const activeTaskCount = props.nav?.activeTaskCount ?? 0;
    // A thread page has no tab bar below `sm`; its composer and tools row sit at the bottom instead.
    const toastOffset = threadIdOfUrl(url) !== null ? 'max-sm:bottom-[calc(9rem+env(safe-area-inset-bottom))] sm:max-lg:bottom-[calc(5.75rem+env(safe-area-inset-bottom))]' : 'max-lg:bottom-[calc(5.75rem+env(safe-area-inset-bottom))]';

    // The tab favicon wears a pip while tasks are running, so a backgrounded
    // Yak tab still says whether anything is in flight.
    useBrandFavicon(YAK_MARK, YAK_BRAND_COLOR, { pip: activeTaskCount > 0 ? YAK_ACTIVITY_PIP : null });

    // The phone's web view draws the page alone: its drawer, tabs and sheets are native.
    if (props.embed !== null) {
        return (
            <div className="relative flex h-dvh w-full flex-col overflow-clip bg-app" data-testid="embed-shell">
                {children}
                <EmbedBridge />
                <FlashToasts />
                <ToastHost />
            </div>
        );
    }

    if (threadIdOfUrl(url) !== null && isPanelFrameUrl(url)) {
        return <PanelFrameShell url={url}>{children}</PanelFrameShell>;
    }

    // Below `lg` there is no app bar: each page's own header is the top row,
    // and the content column pads itself clear of the status bar when Yak
    // runs from the home screen under `viewport-fit=cover`.
    return (
        <div className="relative flex h-dvh w-full flex-col overflow-clip lg:flex-row" data-testid="app-shell">
            <Sidebar />
            <div className="relative flex min-h-0 min-w-0 flex-1 flex-col bg-app max-lg:pt-[env(safe-area-inset-top)] max-lg:[&>header]:pl-12">
                <MobileNavToggle />
                <SetupBar />
                {children}
            </div>
            <MobileTabBar />
            <MobileNavSheet />
            <FlashToasts />
            <AppCommandPalette />
            <NewThreadDialogHost />
            <ToastHost className={toastOffset} />
        </div>
    );
}
