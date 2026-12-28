import path from 'node:path';
import { app, BaseWindow, ipcMain, nativeTheme, powerMonitor, session, shell as electronShell, webFrameMain, WebContentsView } from 'electron';
import { acceptTabStatus, isBridgeSender, isPreviewFrame, isTrustedSender, previewFrameFailure, withTabStatuses, type TabStatus } from './bridge';
import { resolveAppUrl } from './config';
import { InstallationSet } from './installations/InstallationSet';
import { InstallationsController } from './installations/InstallationsController';
import { HtmlFullscreen } from './htmlFullscreen';
import { decideFullscreenLayout } from './fullscreenLayout';
import { consumeUpdateMarker, decideKeptHidden, startIdleInstallWatcher, writeUpdateMarker } from './idleInstall';
import { prepareUpdateInstall } from './updater';
import { decideBeforeQuit, isUpdateInstallable, decideShowWindow, decideWindowVisibility, QuitGuard, recoverFromInstall as recoverInstall, ShutdownFlag, restartToUpdate, startInstall } from './windowClose';
import { LoadWatcher } from './connection/LoadWatcher';
import { decideCrash } from './connection/retrySchedule';
import { handleNoticeAction, Notices } from './notices/Notices';
import { OpeningNotice, PAGE_IS_DRAWN_SCRIPT } from './notices/OpeningNotice';
import { decideFragmentMove, deepLinkTarget, findInstallationForLink, findTabForTarget, fragmentScript, parseDeepLink } from './links/deepLinks';
import { allowsSubframeNavigation, installationPartition, routeLink, type TabKind } from './links/linkRules';
import { isPermissionAllowed, isSafeExternalUrl } from './origin';
import {
    emptyPersistedWindow,
    sameOriginTabs,
    savePersistedWindow,
    withInstallationTabs,
    type PersistedWindow,
} from './persistence';
import { TabManager, type TabRecord, type TabsState } from './TabManager';
import { quickLink } from './quick/sharedQuickLink';
import type { Installation } from './quick/QuickLink';
import { ensureQuickRunning } from './quick/quickProcess';
import { SessionKeeper } from './signIn/SessionKeeper';
import { SignInController } from './signIn/SignInController';
import { isSignInPage, restoredTabUrl, tabUrlFor } from './signIn/signInPolicy';
import { shortTitle } from './shortTitle';
import { historyForWake, TabSleeper, type SleepingHistory } from './sleep/TabSleeper';

export const TAB_STRIP_HEIGHT = 40;

export type Shell = {
    window: BaseWindow;
    tabs: TabManager;
    /** Opens the saved tabs, each under its installation. */
    restore(saved: PersistedWindow): void;
    /** A new tab on the active installation's home page. */
    newTab(): void;
    /** Dock click or a second start: shows the window with an installation, opens Yak Quick's connect window without one. */
    showOrConnect(): 'show' | 'connect' | 'wait';
    /** Opens a `yak-desktop://open` address; anything the policy refuses is dropped. */
    openDeepLink(url: string): Promise<void>;
    reloadActiveTab(): void;
    navigateActiveTab(direction: 'back' | 'forward'): void;
    /** Opens or closes Electron's DevTools for the active tab; they cover its frames too. */
    toggleDevTools(): void;
    /** Tells the pages that have the bridge, now and when they load later, that an update waits for a restart. */
    announceUpdateReady(version: string): void;
    announceUpdateStaged(): void;
    /** "Restart to Update" from the update check dialog; does nothing unless an update is staged. */
    restartToUpdate(): void;
};

export type NavState = { canGoBack: boolean; canGoForward: boolean };

/** What the strip draws: the tabs of the active installation and the installations to switch between. */
export type StripState = { tabs: (TabRecord & { status: TabStatus; isAsleep: boolean })[]; activeId: number | null } & {
    installations: Pick<Installation, 'id' | 'name' | 'letter' | 'state'>[];
    activeInstallationId: string | null;
};

const NOTICE_PAGE = path.join(__dirname, '../pages/notice.html');

/** The background of Yak's pages (`bg-app`), so a view that has not drawn yet does not flash white in the dark. */
function pageBackground(): string {
    return nativeTheme.shouldUseDarkColors ? '#0f1011' : '#fbfbfc';
}

const preparedPartitions = new Set<string>();

/** Permission handlers and the user agent suffix the server's redeem route requires, set when a partition is first used. */
function preparePartition(partition: string, allowedUrl: () => string): void {
    if (preparedPartitions.has(partition)) return;
    preparedPartitions.add(partition);
    const appSession = session.fromPartition(partition);
    appSession.setUserAgent(`${appSession.getUserAgent()} YakDesktop/${app.getVersion()}`);
    // Deny by default; the decision lives in isPermissionAllowed.
    appSession.setPermissionRequestHandler((_contents, permission, callback, details) => {
        callback(isPermissionAllowed(permission, details.requestingUrl, allowedUrl()));
    });
    appSession.setPermissionCheckHandler((_contents, permission, requestingOrigin) =>
        isPermissionAllowed(permission, requestingOrigin, allowedUrl()),
    );
    appSession.setDevicePermissionHandler(() => false);
    // A tab that wakes restores its history, which Chromium answers from its cache however old it is. Pages are asked for
    // past the cache, so the tab shows the thread as it is now. Scripts and images still come from the cache.
    appSession.webRequest.onBeforeSendHeaders({ urls: ['<all_urls>'], types: ['mainFrame'] }, (details, callback) => {
        callback({ requestHeaders: { ...details.requestHeaders, 'Cache-Control': 'no-cache' } });
    });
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

export function buildShell(options: { startQuick: () => Promise<void>; restartToUpdate: () => void; startHidden?: boolean }): Shell {
    const window = new BaseWindow({
        width: 1280,
        height: 840,
        minWidth: 700,
        minHeight: 500,
        titleBarStyle: 'hiddenInset',
        title: 'Yak',
        show: false,
    });

    const views = new Map<number, WebContentsView>();
    const tabStatuses = new Map<number, TabStatus>();
    let updateReadyVersion: string | null = null;
    // The start after an idle install keeps the window hidden until the person asks for it.
    let isKeptHiddenAfterUpdate = options.startHidden === true;
    const sessionKeeper = new SessionKeeper(quickLink);
    const installationSet = new InstallationSet();
    const persistence: { current: PersistedWindow } = { current: emptyPersistedWindow };
    let activeTabId: number | null = null;

    // The pieces below call each other, so they reach one another through these bindings once all are built.
    const notices: Notices = new Notices({
        createView: () => {
            const view = new WebContentsView({ webPreferences: { sandbox: true, contextIsolation: true } });
            view.setBackgroundColor(pageBackground());
            return view;
        },
        noticePage: NOTICE_PAGE,
        addToWindow: (view) => window.contentView.addChildView(view as WebContentsView),
        removeFromWindow: (view) => window.contentView.removeChildView(view as WebContentsView),
        layout: () => layout(),
        hasTab: (tabId) => tabs.state.tabs.some((tab) => tab.id === tabId),
        installationIdOfTab: (tabId) => tabs.state.tabs.find((tab) => tab.id === tabId)?.installationId ?? null,
        activeTabId: () => activeTabId,
        isHeldHidden: (tabId) => htmlFullscreen.tabId === tabId,
        focusTab: (tabId) => views.get(tabId)?.webContents.focus(),
        onAction: (tabId, action) =>
            handleNoticeAction(
                {
                    hasTab: (id) => tabs.state.tabs.some((tab) => tab.id === id),
                    kindOf: (id) => notices.kindOf(id),
                    openConnect: () => quickLink.openConnect(),
                    retryNow: (id) => loadWatcher.retryNow(id),
                    retryQuick: () => void installations.retryQuick(),
                    resumeTab: (id) => {
                        signIn.resumeTab(id);
                        opening.start(id, true);
                    },
                },
                tabId,
                action,
            ),
    });

    const opening = new OpeningNotice({
        show: (tabId, page) => notices.show(tabId, page, null, { name: openingName(tabId) }),
        remove: (tabId) => notices.remove(tabId),
        kindOf: (tabId) => notices.kindOf(tabId),
        activeTabId: () => activeTabId,
    });

    /** A tab that never had a page has no title yet, so its installation is named. */
    function openingName(tabId: number): string {
        const tab = tabs.state.tabs.find((candidate) => candidate.id === tabId);
        return tab === undefined || tab.title === tab.url ? (installationOfTab(tabId)?.name ?? 'Yak') : shortTitle(tab.title);
    }

    const signIn = new SignInController({
        notices,
        redeem: (view, installation, path) => sessionKeeper.redeem(view as WebContentsView, installation, path),
        retryQuick: () => void installations.retryQuick(),
        viewOf: (tabId) => views.get(tabId),
        installationOfTab,
        now: () => Date.now(),
    });

    const loadWatcher = new LoadWatcher({
        showNotice: (tabId, page, installation, extraQuery) => notices.show(tabId, page, installation as Installation, extraQuery),
        removeNotice: (tabId) => notices.remove(tabId),
        noticeKindOf: (tabId) => notices.kindOf(tabId),
    });

    const installations: InstallationsController = new InstallationsController({
        quick: quickLink,
        ensureQuickRunning: () => ensureQuickRunning(quickLink, options.startQuick),
        installationSet,
        tabs: {
            get state() {
                return tabs.state;
            },
            get scoped() {
                return tabs.scoped;
            },
            closeWhere: (matches) => tabs.closeWhere(matches),
            setScope: (scope) => tabs.setScope(scope),
            open: (url, activate, meta) => tabs.open(url, activate, meta),
            activate: (id) => tabs.activate(id),
            lastActiveFor: (id) => tabs.lastActiveFor(id),
        },
        persistence,
        savePersistedWindow,
        notices,
        resumeTab: (tabId) => signIn.resumeTab(tabId),
        resumeSignedOut: () => signIn.resumeSignedOut(),
        // A sleeping tab has its page as far as the list of installations goes: only looking at it wakes it.
        hasView: (tabId) => views.has(tabId) || sleeper.isAsleep(tabId),
        createView: (tab, installation) => createView(tab, installation),
        clearInstallationData,
        showWindow: ({ steal, isRequired }) => {
            const kept = decideKeptHidden({ isKeptHidden: isKeptHiddenAfterUpdate, isRequired });
            isKeptHiddenAfterUpdate = kept.isKeptHidden;
            if (window.isDestroyed() || kept.suppress) return;
            showWindow();
            window.focus();
            if (steal && process.platform === 'darwin') app.focus({ steal: true });
        },
        hideWindow: () => {
            if (!window.isDestroyed()) window.hide();
        },
        openConnect: () => void quickLink.openConnect().catch(() => undefined),
        appUrl: resolveAppUrl,
    });

    quickLink.onInstallationsChanged(() => void installations.refresh());

    async function clearInstallationData(installationId: string): Promise<void> {
        const storage = session.fromPartition(installationPartition(installationId));
        await storage.clearStorageData().catch(() => undefined);
        await storage.clearCache().catch(() => undefined);
    }

    const tabStrip = new WebContentsView({
        webPreferences: {
            preload: path.join(__dirname, '../preload/tabstrip.js'),
        },
    });

    function layout(): void {
        const { width, height } = window.getContentBounds();
        tabStrip.setBounds({ x: 0, y: 0, width, height: TAB_STRIP_HEIGHT });
        const below = decideFullscreenLayout({ content: { width, height }, isHtmlFullscreen: false, stripHeight: TAB_STRIP_HEIGHT }).page;
        for (const view of [...views.values(), ...notices.views.values()]) view.setBounds(below);
        if (htmlFullscreen.tabId === null) return;
        const fullscreen = decideFullscreenLayout({ content: { width, height }, isHtmlFullscreen: true, stripHeight: TAB_STRIP_HEIGHT });
        views.get(htmlFullscreen.tabId)?.setBounds(fullscreen.page);
    }

    const htmlFullscreen = new HtmlFullscreen({
        activeTabId: () => activeTabId,
        isWindowFullScreen: () => window.isFullScreen(),
        isWindowAlive: () => !window.isDestroyed(),
        setWindowFullScreen: (isFullScreen) => window.setFullScreen(isFullScreen),
        setStripVisible: (isVisible) => tabStrip.setVisible(isVisible),
        setNoticeVisible: (tabId, isVisible) => notices.views.get(tabId)?.setVisible(isVisible),
        exitPage: (tabId) => {
            void views.get(tabId)?.webContents.executeJavaScript('document.fullscreenElement && document.exitFullscreen()').catch(() => undefined);
        },
        layout: () => layout(),
        afterWindowLeavesFullScreen: (callback) => {
            let hasRun = false;
            const run = (): void => {
                if (hasRun) return;
                hasRun = true;
                clearTimeout(fallback);
                callback();
            };
            const fallback = setTimeout(run, 1000);
            window.once('leave-full-screen', run);
        },
    });
    window.on('leave-full-screen', () => htmlFullscreen.windowLeftFullScreen());

    /** Every way the window comes back goes through here, so a hide that is still waiting for full screen to end is dropped. */
    function showWindow(): void {
        isKeptHiddenAfterUpdate = false;
        htmlFullscreen.cancelPendingHide();
        window.show();
    }

    const sleeper = new TabSleeper({
        tabIds: () => tabs.state.tabs.filter((tab) => !tab.preview).map((tab) => tab.id),
        viewOf: (tabId) => views.get(tabId),
        activeTabId: () => activeTabId,
        statusOf: (tabId) => tabStatuses.get(tabId) ?? 'none',
        hasNotice: (tabId) => notices.kindOf(tabId) !== undefined,
        now: () => Date.now(),
        onAsleep: (tabId) => {
            const view = views.get(tabId);
            if (view !== undefined) {
                views.delete(tabId);
                window.contentView.removeChildView(view);
            }
            // The person came back at the moment the page went away.
            if (tabId === activeTabId) wakeTab(tabId);
            pushState(tabs.state);
        },
    });
    sleeper.start();

    function wakeTab(tabId: number): void {
        const tab = tabs.state.tabs.find((candidate) => candidate.id === tabId);
        const installation = installationOfTab(tabId);
        if (tab === undefined || installation === null) return;
        const history = sleeper.wake(tabId);
        if (history !== undefined) createView(tab, installation, history);
    }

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

    function stripState(): StripState {
        return {
            tabs: withTabStatuses(tabs.scoped, tabStatuses).map((tab) => ({ ...tab, isAsleep: sleeper.isAsleep(tab.id) })),
            activeId: tabs.state.activeId,
            installations: installationSet.all.map(({ id, name, letter, state }) => ({ id, name, letter, state })),
            activeInstallationId: installationSet.active,
        };
    }

    function pushState(_state: TabsState): void {
        tabStrip.webContents.send('tabs:state', stripState());

        // Debounced restore snapshot per installation; foreign URLs (an OAuth hop, a bad redirect) are dropped so a
        // relaunch always lands on the app. Nothing is saved before Yak Quick has said which installations exist.
        clearTimeout(saveTimer);
        saveTimer = setTimeout(saveNow, 500);
    }

    function saveNow(): void {
        if (!installations.isListKnown) return;
        let next: PersistedWindow = { ...persistence.current, activeInstallation: installationSet.active };
        for (const installation of installationSet.all) {
            if (tabs.state.tabs.some((tab) => tab.installationId === installation.id && !tab.preview)) {
                next = withInstallationTabs(next, installation.id, sameOriginTabs(tabs.serialize(installation.id), installation.url));
            }
        }
        persistence.current = next;
        savePersistedWindow(next);
    }

    // Closing the window hides it and keeps the tabs, unless the app is quitting; quitting writes the last change at once.
    const quitGuard = new QuitGuard(() => {
        clearTimeout(saveTimer);
        saveNow();
    });
    // A downloaded update installs through quitAndInstall, so Yak Quick is asked to save and quit first.
    let updatePreparation: Promise<void> | null = null;
    let isUpdatePrepared = false;
    // Squirrel has staged the update; only then does quitAndInstall install and relaunch.
    let isUpdateStaged = false;
    // macOS emits powerMonitor 'shutdown' before a log out, restart or shut down; the quit that follows must not be held.
    const shutdownFlag = new ShutdownFlag();
    powerMonitor.on('shutdown', () => shutdownFlag.markShutdown());
    async function prepareForUpdate(): Promise<void> {
        try {
            await (updatePreparation ??= prepareUpdateInstall(quickLink));
        } catch (error) {
            updatePreparation = null;
            throw error;
        }
        isUpdatePrepared = true;
    }
    // An install that was called off or never quit the app leaves Yak Quick running again and the preparation forgotten.
    function recoverFromInstall(): void {
        void recoverInstall({
            guard: quitGuard,
            forget: (isQuitByPerson) => {
                updatePreparation = null;
                isUpdatePrepared = false;
                // A quit the person started is not tried again: it ends in a plain quit.
                if (isQuitByPerson) isUpdateStaged = false;
                consumeUpdateMarker(app.getPath('userData'));
            },
            ensureQuickRunning: () => ensureQuickRunning(quickLink, options.startQuick),
            quit: () => app.quit(),
        });
    }
    app.on('before-quit', (event) => {
        quitGuard.quitStarted();
        if (decideBeforeQuit({ isUpdateStaged, isUpdatePrepared, isSystemShuttingDown: shutdownFlag.isActive }) === 'prepare-then-install') {
            event.preventDefault();
            // A Yak Quick that does not answer must not swallow the person's quit; its quit marker brings it back after the install.
            void prepareForUpdate()
                .catch(() => {})
                .then(() => {
                    isUpdatePrepared = true;
                    writeUpdateMarker(app.getPath('userData'), 'quit-after-update');
                    startInstall(options.restartToUpdate, recoverFromInstall);
                });
        }
    });
    const idleInstall = startIdleInstallWatcher({
        systemIdleSeconds: () => powerMonitor.getSystemIdleTime(),
        install: () =>
            restartToUpdate({
                isAllowed: isUpdateInstallable({ readyVersion: updateReadyVersion, isUpdateStaged }) && !window.isVisible(),
                guard: quitGuard,
                prepareUpdateInstall: prepareForUpdate,
                // The person may have opened the window while Yak Quick was saving; then the install waits for a later check.
                isStillAllowed: () => !window.isDestroyed() && !window.isVisible(),
                recover: recoverFromInstall,
                restart: () => {
                    writeUpdateMarker(app.getPath('userData'), 'after-update');
                    options.restartToUpdate();
                },
            }),
    });
    window.on('show', () => idleInstall.windowShown());
    window.on('hide', () => idleInstall.windowHidden());
    window.on('closed', () => {
        idleInstall.stop();
        sleeper.stop();
    });
    window.on('close', (event) => {
        if (quitGuard.closeDecision(process.platform) === 'hide') {
            event.preventDefault();
            htmlFullscreen.hideWindow(() => {
                if (!window.isDestroyed()) window.hide();
            });
        }
    });

    function installationOfTab(tabId: number): Installation | null {
        return installationSet.get(tabs.state.tabs.find((tab) => tab.id === tabId)?.installationId ?? null);
    }

    /** Opens an address in a tab of the installation, or in the browser when the route says so. */
    function openRoute(installation: Installation, route: 'tab' | 'previewTab' | 'external', url: string, activate: boolean): void {
        if (route === 'tab') {
            tabs.open(url, activate, { installationId: installation.id });
        } else if (route === 'previewTab') {
            tabs.open(url, activate, { installationId: installation.id, preview: true });
        } else if (isSafeExternalUrl(url)) {
            void electronShell.openExternal(url);
        }
    }

    /** `history` is where a tab was before it slept; without it the tab loads its address. */
    function createView(tab: TabRecord, installation: Installation, history?: SleepingHistory): void {
        const installationId = installation.id;
        const isPreview = tab.preview;
        const partition = installationPartition(installationId);
        // Previews share the installation's partition (the server's bounce trades the session for a cookie of the preview host) but never get the bridge.
        // An installation tab loads the page preload, which exposes the bridge only on pages of the installation's origin, at every load.
        preparePartition(partition, () => installationSet.get(installationId)?.url ?? 'about:blank');
        const view = new WebContentsView({
            webPreferences: isPreview
                ? { partition }
                : {
                      partition,
                      preload: path.join(__dirname, '../preload/page.js'),
                      additionalArguments: [`--yak-origin=${new URL(installation.url).origin}`, `--yak-version=${app.getVersion()}`],
                  },
        });
        // A preview shows somebody's own app, which may count on the white of a browser.
        if (!isPreview) view.setBackgroundColor(pageBackground());
        views.set(tab.id, view);
        window.contentView.addChildView(view);
        layout();
        view.setVisible(tab.id === activeTabId);
        if (!isPreview) signIn.watch(tab.id, view, installation);
        const kind: TabKind = isPreview ? 'preview' : 'installation';
        const current = (): Installation => installationSet.get(installationId) ?? installation;
        const routeOf = (trigger: 'redirect' | 'click' | 'open', url: string) =>
            routeLink(kind, trigger, url, { origin: current().url, previewHostSuffix: current().previewHostSuffix });

        // A preview page runs branch code: it never takes over the window.
        view.webContents.on('enter-html-full-screen', () => {
            if (!isPreview) {
                htmlFullscreen.enter(tab.id);
                return;
            }
            void view.webContents.executeJavaScript('document.fullscreenElement && document.exitFullscreen()').catch(() => undefined);
        });
        view.webContents.on('leave-html-full-screen', () => htmlFullscreen.pageLeft(tab.id));
        view.webContents.on('render-process-gone', () => htmlFullscreen.pageGone(tab.id));
        view.webContents.on('destroyed', () => htmlFullscreen.pageGone(tab.id));
        view.webContents.on('did-start-navigation', (details) => {
            if (details.isMainFrame && !details.isSameDocument) htmlFullscreen.pageGone(tab.id);
        });
        view.webContents.on('page-title-updated', (_event, title) => tabs.setTitle(tab.id, title));
        view.webContents.on('did-navigate', (_event, url) => {
            // Each page load sets its own dot; the last page's does not carry over.
            if (tabStatuses.delete(tab.id)) pushState(tabs.state);
            tabs.setUrl(tab.id, tabUrlFor(url, signIn.stateOf(tab.id), installation.url));
            if (tab.id === activeTabId) pushNavState();
        });
        view.webContents.on('did-navigate-in-page', (_event, url) => {
            tabs.setUrl(tab.id, url);
            if (tab.id === activeTabId) pushNavState();
        });

        loadWatcher.watch(tab.id, view, installation, current, isPreview);

        if (!isPreview) {
            const isInstallationPage = (): boolean => isTrustedSender(view.webContents.getURL(), new URL(current().url).origin);
            const framePlace = (processId: number, routingId: number): { name: string; isDirectChild: boolean } | null => {
                const frame = webFrameMain.fromId(processId, routingId) ?? null;
                return frame && { name: frame.name, isDirectChild: frame.parent === view.webContents.mainFrame };
            };
            view.webContents.on('did-fail-load', (_event, code, reason, url, isMainFrame, processId, routingId) => {
                if (isMainFrame || !isInstallationPage()) return;
                const failure = previewFrameFailure(framePlace(processId, routingId), url, code, reason);
                if (failure !== null) view.webContents.send('desktop:frame-failed', failure);
            });
            // Fires for a page that loaded, also after going back, and never for one that failed.
            view.webContents.on('did-frame-navigate', (_event, _url, _status, _statusText, isMainFrame, processId, routingId) => {
                if (isMainFrame || !isInstallationPage()) return;
                if (isPreviewFrame(framePlace(processId, routingId))) view.webContents.send('desktop:frame-loaded');
            });
            opening.start(tab.id);
            // The page answered after "does not answer" or a sign-in, but it has not drawn yet.
            view.webContents.on('did-navigate', () => opening.refresh(tab.id));
            view.webContents.on('dom-ready', () => {
                if (isSignInPage(view.webContents.getURL(), installation.url)) return;
                // The frame runs the script at once; `webContents.executeJavaScript` waits until the last image has loaded.
                void view.webContents.mainFrame
                    .executeJavaScript(PAGE_IS_DRAWN_SCRIPT)
                    .then(() => opening.finish(tab.id))
                    .catch(() => undefined);
            });
        }

        // One free reload per 30s window; a tab that keeps dying gets a visible "Crashed" label instead of a reload loop.
        let lastReloadAt: number | null = null;
        view.webContents.on('render-process-gone', () => {
            const now = Date.now();
            if (decideCrash(lastReloadAt, now) === 'reload') {
                lastReloadAt = now;
                view.webContents.reload();
            } else {
                tabs.setTitle(tab.id, 'Crashed -- ⌘R to reload');
            }
        });

        // ⌘-click / target=_blank stays inside the shell as a new tab;
        // anything foreign goes to the real browser. A plain ⌘-click reports
        // 'background-tab' (open behind the current tab); ⌘⇧-click and
        // window.open report a foreground disposition and jump to the front.
        // An in-page link to a foreign site (in a message from the agent, say) leaves the
        // shell: the tab never shows another origin with the bridge attached.
        const routeNavigation = (trigger: 'redirect' | 'click') => (event: { preventDefault(): void; isMainFrame?: boolean }, url: string): void => {
            // Only the main frame is routed; a subframe redirect is never opened as a tab or in the system browser.
            if (event.isMainFrame === false) {
                if (!allowsSubframeNavigation(url)) event.preventDefault();
                return;
            }
            const route = routeOf(trigger, url);
            if (route === 'stay') return;
            event.preventDefault();
            openRoute(current(), route, url, true);
        };
        view.webContents.on('will-navigate', routeNavigation('click'));
        view.webContents.on('will-redirect', routeNavigation('redirect'));
        view.webContents.on('select-bluetooth-device', (event, _devices, callback) => {
            event.preventDefault();
            callback('');
        });
        // A subframe (the Preview panel's iframe) loads any web page, since it never gets the bridge; other schemes are blocked, never handed to the system.
        view.webContents.on('will-frame-navigate', (event) => {
            if (event.isMainFrame || allowsSubframeNavigation(event.url)) return;
            event.preventDefault();
        });

        view.webContents.setWindowOpenHandler((details) => {
            openRoute(current(), routeOf('open', details.url) as 'tab' | 'previewTab' | 'external', details.url, details.disposition !== 'background-tab');
            return { action: 'deny' };
        });

        const url = isPreview ? tab.url : restoredTabUrl(tab.url, installation.url);
        // A load that fails is LoadWatcher's to report.
        if (history !== undefined && history.entries.length > 0) void view.webContents.navigationHistory.restore(historyForWake(history, url)).catch(() => undefined);
        else void view.webContents.loadURL(url);
        if (tab.id === activeTabId) view.webContents.focus();
    }

    const tabs = new TabManager({
        onTabAdded(tab) {
            void installations.startTab(tab);
        },

        onTabRemoved(id) {
            htmlFullscreen.pageGone(id);
            loadWatcher.clear(id);
            opening.finish(id);
            notices.remove(id);
            signIn.dropFlight(id);
            sleeper.forget(id);
            tabStatuses.delete(id);
            signIn.forgetState(id);
            const view = views.get(id);
            if (view === undefined) return;
            views.delete(id);
            window.contentView.removeChildView(view);
            view.webContents.close();
        },

        onActiveChanged(id) {
            htmlFullscreen.activeChanged(id);
            activeTabId = id;
            if (id !== null) {
                sleeper.shown(id);
                wakeTab(id);
                opening.refresh(id);
            }
            for (const [tabId, view] of [...views, ...notices.views]) {
                view.setVisible(tabId === id);
            }
            const active = id === null ? null : (notices.views.get(id) ?? views.get(id));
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

    function newTab(): void {
        const installation = installationSet.get(installationSet.active);
        if (installation === null) {
            void quickLink.openConnect().catch(() => undefined);
            return;
        }
        tabs.open(new URL('/', installation.url).toString(), true, { installationId: installation.id });
    }

    /** The tab and page behind a bridge message; the handlers below act only when acceptTabStatus-style checks pass. */
    function senderOf(event: Electron.IpcMainEvent | Electron.IpcMainInvokeEvent): Parameters<typeof acceptTabStatus>[0] {
        const found = [...views].find(([, view]) => view.webContents.id === event.sender.id);
        const record = found === undefined ? undefined : tabs.state.tabs.find((tab) => tab.id === found[0]);
        const installation = installationSet.get(record?.installationId ?? null);
        return {
            isMainFrame: event.senderFrame?.parent === null,
            url: event.senderFrame?.url ?? '',
            tab: record === undefined || installation === null ? null : { id: record.id, isPreview: record.preview, installationOrigin: new URL(installation.url).origin },
        };
    }

    ipcMain.on('desktop:tab-status', (event, raw: unknown) => {
        const accepted = acceptTabStatus(senderOf(event), raw);
        if (accepted === null) return;
        if (accepted.status === 'none') tabStatuses.delete(accepted.tabId);
        else tabStatuses.set(accepted.tabId, accepted.status);
        pushState(tabs.state);
    });
    ipcMain.handle('desktop:update-version', (event) => (isBridgeSender(senderOf(event)) ? updateReadyVersion : null));
    function restartToUpdateIfAllowed(isAllowed: boolean): void {
        void restartToUpdate({
            isAllowed: isAllowed && isUpdateInstallable({ readyVersion: updateReadyVersion, isUpdateStaged }),
            guard: quitGuard,
            prepareUpdateInstall: prepareForUpdate,
            recover: recoverFromInstall,
            restart: options.restartToUpdate,
        });
    }
    ipcMain.on('desktop:restart-to-update', (event) => restartToUpdateIfAllowed(isBridgeSender(senderOf(event))));

    function announceUpdateStaged(): void {
        isUpdateStaged = true;
    }

    function announceUpdateReady(version: string): void {
        updateReadyVersion = version;
        idleInstall.updateReady();
        for (const [tabId, view] of views) {
            const record = tabs.state.tabs.find((tab) => tab.id === tabId);
            const installation = installationSet.get(record?.installationId ?? null);
            if (record === undefined || record.preview || installation === null || view.webContents.isDestroyed()) continue;
            if (isTrustedSender(view.webContents.getURL(), new URL(installation.url).origin)) view.webContents.send('desktop:update-ready', version);
        }
    }

    ipcMain.on('tabs:new', newTab);
    ipcMain.on('tabs:close', (_event, id: number) => tabs.close(id));
    ipcMain.on('tabs:activate', (_event, id: number) => tabs.activate(id));
    ipcMain.on('tabs:reorder', (_event, from: number, to: number) => tabs.reorder(from, to));
    ipcMain.on('installations:switch', (_event, id: unknown) => {
        if (typeof id === 'string') installations.switchInstallation(id);
    });

    function navigateActiveTab(direction: 'back' | 'forward'): void {
        const history = activeView()?.webContents.navigationHistory;
        if (direction === 'back' && history?.canGoBack()) history.goBack();
        if (direction === 'forward' && history?.canGoForward()) history.goForward();
    }

    function toggleDevTools(): void {
        const contents = activeView()?.webContents;
        if (contents === undefined) return;
        if (contents.isDevToolsOpened()) contents.closeDevTools();
        else contents.openDevTools({ mode: 'detach' });
    }

    ipcMain.on('tabs:back', () => navigateActiveTab('back'));
    ipcMain.on('tabs:forward', () => navigateActiveTab('forward'));

    /** Focuses an open tab of the installation already on this path and query and moves it to the link's fragment, else opens one. */
    function openOrFocusTab(installation: Installation, url: string): void {
        const existing = findTabForTarget(tabs.state.tabs, installation.id, url);
        if (existing === undefined) {
            tabs.open(url, true, { installationId: installation.id });
            return;
        }
        // A tab without a page (restored or asleep) loads the link's address, with its fragment, once it is shown.
        const view = views.get(existing.id);
        const fragment = new URL(url).hash.slice(1);
        const move = decideFragmentMove(view !== undefined, fragment);
        if (move === 'address') tabs.setUrl(existing.id, url);
        tabs.activate(existing.id);
        // The page scrolls on `hashchange`; nothing reloads, so a reply being typed stays.
        if (move === 'script') void view?.webContents.executeJavaScript(fragmentScript(fragment)).catch(() => undefined);
    }

    /** A link from Yak Quick is untrusted: it needs a known installation and a plain path on that installation's origin. */
    async function openDeepLink(url: string): Promise<void> {
        const link = parseDeepLink(url);
        if (link === null) return;
        if ((await installations.load()) !== 'ready') return;
        if (findInstallationForLink(installationSet.all, link) === null) {
            await installations.refresh();
        }
        const installation = findInstallationForLink(installationSet.all, link);
        if (installation === null) return;
        // An installation without tabs gets the linked page as its first tab instead of its home page.
        const hadTabs = tabs.state.tabs.some((tab) => tab.installationId === installation.id);
        if (hadTabs) installations.switchInstallation(installation.id);
        openOrFocusTab(installation, deepLinkTarget(link, installation.url));
        if (!hadTabs) installations.switchInstallation(installation.id);
        if (decideShowWindow(window.isDestroyed()) === 'quit') {
            app.quit();
            return;
        }
        showWindow();
        app.focus({ steal: true });
    }

    function restore(saved: PersistedWindow): void {
        persistence.current = saved;
        const entries = Object.entries(saved.installations).filter(([, data]) => data.urls.length > 0);
        if (entries.length === 0) {
            // Nothing saved: a placeholder tab carries the start-up notices until Yak Quick has answered.
            tabs.open('about:blank');
            return;
        }
        for (const [installationId, data] of entries) tabs.restore(data, { installationId });
        const first = saved.activeInstallation !== null && saved.installations[saved.activeInstallation] !== undefined ? saved.activeInstallation : entries[0][0];
        tabs.setScope(first);
        const visible = tabs.scoped;
        if (visible.length > 0) tabs.activate(tabs.lastActiveFor(first) ?? visible[0].id);
        for (const tab of visible) void installations.startTab(tab);
    }

    /** Dock click or a second start: the window shows once there is an installation; without one Yak Quick's connect window opens. */
    function showOrConnect(): 'show' | 'connect' | 'wait' {
        const decision = decideWindowVisibility({ installationsState: installations.state, count: installationSet.all.length });
        if (decision === 'show') {
            showWindow();
            return 'show';
        }
        if (decision === 'wait') return 'wait';
        void quickLink.openConnect().catch(() => undefined);
        return 'connect';
    }

    return {
        window,
        tabs,
        restore,
        showOrConnect,
        newTab,
        openDeepLink,
        reloadActiveTab() {
            const { activeId } = tabs.state;
            if (activeId !== null) views.get(activeId)?.webContents.reload();
        },
        navigateActiveTab,
        toggleDevTools,
        announceUpdateReady,
        announceUpdateStaged,
        restartToUpdate: () => restartToUpdateIfAllowed(true),
    };
}
