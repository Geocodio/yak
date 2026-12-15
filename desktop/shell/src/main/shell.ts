import path from 'node:path';
import { app, BaseWindow, ipcMain, session, shell as electronShell, WebContentsView } from 'electron';
import { homeUrl, resolveAppUrl } from './config';
import { isPermissionAllowed, isSafeExternalUrl, isSameOrigin as sharesOrigin } from './origin';
import { savePersistedTabs } from './persistence';
import { TabManager, type TabRecord, type TabsState } from './TabManager';
import { quickLink } from './quick/sharedQuickLink';
import type { Installation } from './quick/QuickLink';
import { ensureQuickRunning } from './quick/quickProcess';
import { SessionKeeper } from './signIn/SessionKeeper';
import {
    decideSignIn,
    eventForNavigation,
    initialSignInState,
    markRedeemed,
    observeStart,
    pageForNotice,
    quickStartNotice,
    type NoticePage,
    type TabSignInState,
} from './signIn/signInPolicy';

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

/** Used only when Yak Quick knows no installation at the shell's address. */
const FALLBACK_PARTITION = 'persist:yak';

const NOTICE_PAGE = path.join(__dirname, '../pages/notice.html');

type Resolution = { status: 'ready'; installation: Installation | null } | { status: 'unavailable' };

const preparedPartitions = new Set<string>();

/** Permission handlers and the user agent suffix the server's redeem route requires, set when a partition is first used. */
function preparePartition(partition: string): void {
    if (preparedPartitions.has(partition)) return;
    preparedPartitions.add(partition);
    const appSession = session.fromPartition(partition);
    appSession.setUserAgent(`${appSession.getUserAgent()} YakDesktop/${app.getVersion()}`);
    // Deny by default; the decision lives in isPermissionAllowed.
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
}

function isSameOrigin(url: string): boolean {
    return sharesOrigin(url, resolveAppUrl());
}

export function buildShell(options: { startQuick: () => Promise<void> }): Shell {
    const window = new BaseWindow({
        width: 1280,
        height: 840,
        minWidth: 700,
        minHeight: 500,
        titleBarStyle: 'hiddenInset',
        title: 'Yak',
    });

    const views = new Map<number, WebContentsView>();
    const noticeViews = new Map<number, WebContentsView>();
    const noticeKinds = new Map<number, NoticePage>();
    const signInStates = new Map<number, TabSignInState>();
    const sessionKeeper = new SessionKeeper(quickLink);

    let resolution: Promise<Resolution> | null = null;

    /** Waits for Yak Quick and picks the installation at the shell's address. */
    function resolveInstallation(): Promise<Resolution> {
        resolution ??= (async (): Promise<Resolution> => {
            if (resolveAppUrl() === 'about:blank') return { status: 'ready', installation: null };
            if ((await ensureQuickRunning(quickLink, options.startQuick)) === 'unavailable') return { status: 'unavailable' };
            const answer = await quickLink.installations();
            if ('error' in answer) return { status: 'unavailable' };
            const installation = answer.installations.find((candidate) => isSameOrigin(candidate.url)) ?? null;
            return { status: 'ready', installation };
        })();
        return resolution;
    }

    const tabStrip = new WebContentsView({
        webPreferences: {
            preload: path.join(__dirname, '../preload/tabstrip.js'),
        },
    });

    function layout(): void {
        const { width, height } = window.getContentBounds();
        tabStrip.setBounds({ x: 0, y: 0, width, height: TAB_STRIP_HEIGHT });
        for (const view of [...views.values(), ...noticeViews.values()]) {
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

    function removeNotice(tabId: number): void {
        const notice = noticeViews.get(tabId);
        if (notice === undefined) return;
        noticeViews.delete(tabId);
        noticeKinds.delete(tabId);
        window.contentView.removeChildView(notice);
        notice.webContents.close();
    }

    /** A local page over the tab; it has no preload and no Node, and its buttons are yak-notice: links caught here. */
    function showNotice(tabId: number, page: NoticePage, installation: Installation | null): void {
        if (!tabs.state.tabs.some((tab) => tab.id === tabId)) return;
        removeNotice(tabId);
        const notice = new WebContentsView({ webPreferences: { sandbox: true, contextIsolation: true } });
        noticeViews.set(tabId, notice);
        noticeKinds.set(tabId, page);
        window.contentView.addChildView(notice);
        layout();
        notice.setVisible(tabId === activeTabId);
        notice.webContents.on('will-navigate', (event, url) => {
            if (!url.startsWith('yak-notice:')) return;
            event.preventDefault();
            void handleNoticeAction(tabId, url.slice('yak-notice:'.length), installation);
        });
        const name = installation?.name ?? new URL(resolveAppUrl()).host;
        void notice.webContents.loadFile(NOTICE_PAGE, { query: { notice: page, name } });
    }

    async function handleNoticeAction(tabId: number, action: string, installation: Installation | null): Promise<void> {
        const record = tabs.state.tabs.find((tab) => tab.id === tabId);
        if (record === undefined) return;
        if (action === 'signIn') {
            void quickLink.openConnect().catch(() => undefined);
            return;
        }
        if (action !== 'retry') return;
        const page = noticeKinds.get(tabId);
        removeNotice(tabId);
        const view = views.get(tabId);
        if (page === 'quickDidNotStart' && view === undefined) {
            resolution = null;
            void startTab(record);
        } else if (view !== undefined && installation !== null) {
            const wanted = signInStates.get(tabId)?.wantedPath ?? '/';
            signInStates.set(tabId, initialSignInState);
            void view.webContents.loadURL(new URL(wanted, installation.url).toString());
        }
    }

    /** Signs a tab in when it lands on the installation's login page, once per thirty seconds. */
    function watchSignIn(tabId: number, view: WebContentsView, installation: Installation): void {
        signInStates.set(tabId, initialSignInState);
        let loginHandled = false;
        const state = (): TabSignInState => signInStates.get(tabId) ?? initialSignInState;

        const onLanding = (url: string): void => {
            const event = eventForNavigation(state(), url, installation.url);
            if (event === null) return;
            if (event.kind === 'landedElsewhere') {
                loginHandled = false;
                return;
            }
            if (loginHandled) return;
            loginHandled = true;
            const decision = decideSignIn(state(), event, Date.now());
            if (decision.action === 'showNotice') {
                showNotice(tabId, pageForNotice(decision.notice), installation);
            } else if (decision.action === 'redeem') {
                signInStates.set(tabId, markRedeemed(state(), Date.now()));
                void sessionKeeper.redeem(view, installation, decision.path).then((notice) => {
                    if (notice !== null) showNotice(tabId, pageForNotice(notice), installation);
                });
            }
        };

        view.webContents.on('did-start-navigation', (details) => {
            if (!details.isMainFrame || details.isSameDocument) return;
            loginHandled = false;
            signInStates.set(tabId, observeStart(state(), details.url, installation.url));
        });
        view.webContents.on('did-redirect-navigation', (details) => {
            if (details.isMainFrame) onLanding(details.url);
        });
        view.webContents.on('did-navigate', (_event, url) => onLanding(url));
    }

    function createView(tab: TabRecord, installation: Installation | null): void {
        const partition = installation === null ? FALLBACK_PARTITION : `persist:installation-${installation.id}`;
        preparePartition(partition);
        const view = new WebContentsView({ webPreferences: { partition } });
        views.set(tab.id, view);
        window.contentView.addChildView(view);
        layout();
        view.setVisible(tab.id === activeTabId);
        if (installation !== null) watchSignIn(tab.id, view, installation);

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
        if (tab.id === activeTabId) view.webContents.focus();
    }

    async function startTab(tab: TabRecord): Promise<void> {
        const stillOpen = (): boolean => tabs.state.tabs.some((candidate) => candidate.id === tab.id);
        const pendingTimer = setTimeout(() => {
            const page = quickStartNotice('pending');
            if (page !== null) showNotice(tab.id, page, null);
        }, 400);
        const result = await resolveInstallation();
        clearTimeout(pendingTimer);
        if (!stillOpen()) return;
        const page = quickStartNotice(result.status === 'ready' ? 'running' : 'unavailable');
        if (page !== null) {
            showNotice(tab.id, page, null);
            return;
        }
        removeNotice(tab.id);
        createView(tab, result.status === 'ready' ? result.installation : null);
    }

    const tabs = new TabManager({
        onTabAdded(tab) {
            void startTab(tab);
        },

        onTabRemoved(id) {
            removeNotice(id);
            const view = views.get(id);
            if (view === undefined) return;
            views.delete(id);
            signInStates.delete(id);
            window.contentView.removeChildView(view);
            view.webContents.close();
        },

        onActiveChanged(id) {
            activeTabId = id;
            for (const [tabId, view] of [...views, ...noticeViews]) {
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
