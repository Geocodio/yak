import path from 'node:path';
import { app, BaseWindow, ipcMain, session, shell as electronShell, WebContentsView } from 'electron';
import { homeUrl, resolveAppUrl } from './config';
import { isPermissionAllowed, isSafeExternalUrl, isSameOrigin as sharesOrigin } from './origin';
import { savePersistedTabs } from './persistence';
import { TabManager, type TabsState } from './TabManager';

export const TAB_STRIP_HEIGHT = 40;

export type Shell = {
    window: BaseWindow;
    tabs: TabManager;
    /** Focus an existing tab already on this path, else open a new one. */
    openOrFocusTab(url: string): void;
    reloadActiveTab(): void;
    navigateActiveTab(direction: 'back' | 'forward'): void;
};

export type NavState = { canGoBack: boolean; canGoForward: boolean };

const PARTITION = 'persist:yak';

function isSameOrigin(url: string): boolean {
    return sharesOrigin(url, resolveAppUrl());
}

export function buildShell(): Shell {
    // Deny by default; the decision lives in isPermissionAllowed.
    const appSession = session.fromPartition(PARTITION);
    appSession.setPermissionRequestHandler((_contents, permission, callback, details) => {
        callback(isPermissionAllowed(permission, details.requestingUrl, resolveAppUrl()));
    });
    appSession.setPermissionCheckHandler((_contents, permission, requestingOrigin) =>
        isPermissionAllowed(permission, requestingOrigin, resolveAppUrl()),
    );
    appSession.setDevicePermissionHandler(() => false);
    for (const event of ['select-hid-device', 'select-serial-port', 'select-usb-device'] as const) {
        // preventDefault claims the request; calling back with no device resolves it as cancelled.
        (
            appSession as unknown as {
                on(name: string, listener: (event: { preventDefault(): void }, details: unknown, callback: (deviceId?: string | null) => void) => void): void;
            }
        ).on(event, (selectEvent, _details, callback) => {
            selectEvent.preventDefault();
            callback();
        });
    }

    const window = new BaseWindow({
        width: 1280,
        height: 840,
        minWidth: 700,
        minHeight: 500,
        titleBarStyle: 'hiddenInset',
        title: 'Yak',
    });

    const views = new Map<number, WebContentsView>();

    const tabStrip = new WebContentsView({
        webPreferences: {
            preload: path.join(__dirname, '../preload/tabstrip.js'),
        },
    });

    function layout(): void {
        const { width, height } = window.getContentBounds();
        tabStrip.setBounds({ x: 0, y: 0, width, height: TAB_STRIP_HEIGHT });
        for (const view of views.values()) {
            view.setBounds({ x: 0, y: TAB_STRIP_HEIGHT, width, height: height - TAB_STRIP_HEIGHT });
        }
    }

    let activeTabId: number | null = null;

    function activeView(): WebContentsView | undefined {
        return activeTabId === null ? undefined : views.get(activeTabId);
    }

    // The strip's ‹ › buttons reflect the ACTIVE tab's history only.
    function pushNavState(): void {
        const history = activeView()?.webContents.navigationHistory;
        tabStrip.webContents.send('tabs:nav', {
            canGoBack: history?.canGoBack() ?? false,
            canGoForward: history?.canGoForward() ?? false,
        } satisfies NavState);
    }

    let saveTimer: ReturnType<typeof setTimeout> | undefined;

    function pushState(state: TabsState): void {
        tabStrip.webContents.send('tabs:state', state);

        // Debounced restore snapshot; foreign URLs (an OAuth hop, a bad
        // redirect) are dropped so a relaunch always lands on the app.
        clearTimeout(saveTimer);
        saveTimer = setTimeout(() => {
            const snapshot = tabs.serialize();
            savePersistedTabs({ ...snapshot, urls: snapshot.urls.filter(isSameOrigin) });
        }, 500);
    }

    const tabs = new TabManager({
        onTabAdded(tab) {
            const view = new WebContentsView({
                webPreferences: {
                    partition: PARTITION,
                },
            });
            views.set(tab.id, view);
            window.contentView.addChildView(view);
            layout();

            view.webContents.on('page-title-updated', (_event, title) => tabs.setTitle(tab.id, title));
            view.webContents.on('did-navigate', (_event, url) => {
                tabs.setUrl(tab.id, url);
                if (tab.id === activeTabId) pushNavState();
            });
            view.webContents.on('did-navigate-in-page', (_event, url) => {
                tabs.setUrl(tab.id, url);
                if (tab.id === activeTabId) pushNavState();
            });

            // One free auto-reload per 30s window; a tab that keeps dying gets a
            // visible "Crashed" label instead of a reload loop.
            let lastCrashAt = 0;
            view.webContents.on('render-process-gone', () => {
                const now = Date.now();
                if (now - lastCrashAt > 30_000) {
                    lastCrashAt = now;
                    view.webContents.reload();
                } else {
                    tabs.setTitle(tab.id, 'Crashed -- ⌘R to reload');
                }
            });

            // ⌘-click / target=_blank stays inside the shell as a new tab;
            // anything foreign goes to the real browser. A plain ⌘-click reports
            // 'background-tab' (open behind the current tab); ⌘⇧-click and
            // window.open report a foreground disposition and jump to the front.
            // An in-page link to a foreign site (an email body, say) leaves the
            // shell: the tab never shows another origin with the bridge attached.
            const leaveForForeign = (event: { preventDefault(): void }, url: string): void => {
                if (isSameOrigin(url)) return;
                event.preventDefault();
                if (isSafeExternalUrl(url)) void electronShell.openExternal(url);
            };
            view.webContents.on('will-navigate', leaveForForeign);
            view.webContents.on('will-redirect', leaveForForeign);
            view.webContents.on('select-bluetooth-device', (event, _devices, callback) => {
                event.preventDefault();
                callback('');
            });
            // A subframe may not navigate off-origin either; it is blocked, never handed to the system.
            view.webContents.on('will-frame-navigate', (event) => {
                if (event.isMainFrame || event.url.startsWith('about:') || isSameOrigin(event.url)) return;
                event.preventDefault();
            });

            view.webContents.setWindowOpenHandler((details) => {
                if (isSameOrigin(details.url)) {
                    tabs.open(details.url, details.disposition !== 'background-tab');
                } else {
                    if (isSafeExternalUrl(details.url)) void electronShell.openExternal(details.url);
                }
                return { action: 'deny' };
            });

            void view.webContents.loadURL(tab.url);
        },

        onTabRemoved(id) {
            const view = views.get(id);
            if (view === undefined) return;
            views.delete(id);
            window.contentView.removeChildView(view);
            view.webContents.close();
        },

        onActiveChanged(id) {
            activeTabId = id;
            for (const [tabId, view] of views) {
                view.setVisible(tabId === id);
            }
            const active = id === null ? null : views.get(id);
            active?.webContents.focus();
            pushNavState();
        },

        onStateChanged: pushState,
    });

    // The strip renders from pushed state only -- replay it when the strip
    // (re)loads, or it would sit empty until the next tab mutation.
    tabStrip.webContents.on('did-finish-load', () => {
        pushState(tabs.state);
        pushNavState();
    });

    window.contentView.addChildView(tabStrip);
    if (process.env.ELECTRON_RENDERER_URL) {
        void tabStrip.webContents.loadURL(process.env.ELECTRON_RENDERER_URL);
    } else {
        void tabStrip.webContents.loadFile(path.join(__dirname, '../renderer/index.html'));
    }

    window.on('resize', layout);
    layout();

    ipcMain.on('tabs:new', () => tabs.open(homeUrl()));
    ipcMain.on('tabs:close', (_event, id: number) => tabs.close(id));
    ipcMain.on('tabs:activate', (_event, id: number) => tabs.activate(id));
    ipcMain.on('tabs:reorder', (_event, from: number, to: number) => tabs.reorder(from, to));

    function navigateActiveTab(direction: 'back' | 'forward'): void {
        const history = activeView()?.webContents.navigationHistory;
        if (direction === 'back' && history?.canGoBack()) history.goBack();
        if (direction === 'forward' && history?.canGoForward()) history.goForward();
    }

    ipcMain.on('tabs:back', () => navigateActiveTab('back'));
    ipcMain.on('tabs:forward', () => navigateActiveTab('forward'));

    function openOrFocusTab(url: string): void {
        if (!isSameOrigin(url)) return;
        const wanted = new URL(url);
        const existing = tabs.state.tabs.find((tab) => {
            try {
                return new URL(tab.url).pathname === wanted.pathname;
            } catch {
                return false;
            }
        });
        if (existing !== undefined) {
            tabs.activate(existing.id);
        } else {
            tabs.open(url);
        }
        window.show();
        app.focus({ steal: true });
    }

    return {
        window,
        tabs,
        openOrFocusTab,
        reloadActiveTab() {
            const { activeId } = tabs.state;
            if (activeId !== null) views.get(activeId)?.webContents.reload();
        },
        navigateActiveTab,
    };
}
