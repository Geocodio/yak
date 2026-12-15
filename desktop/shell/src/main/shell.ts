import path from 'node:path';
import { app, BaseWindow, ipcMain, session, shell as electronShell, WebContentsView } from 'electron';
import { acceptTabStatus, isBridgeSender, isTrustedSender, withTabStatuses, type TabStatus } from './bridge';
import { resolveAppUrl } from './config';
import { goneInstallations, InstallationSet } from './installations/InstallationSet';
import { decideWindowClose } from './windowClose';
import { RetryState } from './retry/RetryState';
import { decideCrash, decideLoadFailure } from './connection/retrySchedule';
import { deepLinkTarget, parseDeepLink } from './links/deepLinks';
import { installationPartition, routeLink, type TabKind } from './links/linkRules';
import { isPermissionAllowed, isSafeExternalUrl } from './origin';
import {
    dropUnknownInstallations,
    emptyPersistedWindow,
    sameOriginTabs,
    savePersistedWindow,
    withInstallationTabs,
    type PersistedWindow,
} from './persistence';
import { TabManager, type TabRecord, type TabsState } from './TabManager';
import { quickLink } from './quick/sharedQuickLink';
import type { Installation, InstallationsAnswer } from './quick/QuickLink';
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
    RedeemQueue,
    restoredTabUrl,
    safeWantedPath,
    tabsShowing,
    tabUrlFor,
    type Notice,
    type NoticePage,
    type TabSignInState,
} from './signIn/signInPolicy';

export const TAB_STRIP_HEIGHT = 40;

export type Shell = {
    window: BaseWindow;
    tabs: TabManager;
    /** Opens the saved tabs, each under its installation. */
    restore(saved: PersistedWindow): void;
    /** A new tab on the active installation's home page. */
    newTab(): void;
    /** Opens a `yak-desktop://open` address; anything the policy refuses is dropped. */
    openDeepLink(url: string): Promise<void>;
    reloadActiveTab(): void;
    navigateActiveTab(direction: 'back' | 'forward'): void;
    /** Tells the pages that have the bridge, now and when they load later, that an update waits for a restart. */
    announceUpdateReady(version: string): void;
};

export type NavState = { canGoBack: boolean; canGoForward: boolean };

/** What the strip draws: the tabs of the active installation and the installations to switch between. */
export type StripState = { tabs: (TabRecord & { status: TabStatus })[]; activeId: number | null } & {
    installations: Pick<Installation, 'id' | 'name' | 'letter' | 'state'>[];
    activeInstallationId: string | null;
};

const NOTICE_PAGE = path.join(__dirname, '../pages/notice.html');

type LoadStatus = 'ready' | 'unavailable';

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

export function buildShell(options: { startQuick: () => Promise<void>; restartToUpdate: () => void }): Shell {
    const window = new BaseWindow({
        width: 1280,
        height: 840,
        minWidth: 700,
        minHeight: 500,
        titleBarStyle: 'hiddenInset',
        title: 'Yak',
    });

    const views = new Map<number, WebContentsView>();
    const tabStatuses = new Map<number, TabStatus>();
    let updateReadyVersion: string | null = null;
    const noticeViews = new Map<number, WebContentsView>();
    const noticeKinds = new Map<number, NoticePage>();
    const signInStates = new Map<number, TabSignInState>();
    const retryStates = new Map<number, RetryState>();
    const sessionKeeper = new SessionKeeper(quickLink);
    // A flight that never lands fails every tab it held; the redeem starters let a waiter take over a closed owner's flight.
    const redeemQueue = new RedeemQueue((_installationId, tabIds) => settleWaiting(tabIds, 'couldNotSignIn'));
    const redeemStarters = new Map<number, () => void>();

    const installationSet = new InstallationSet();
    let loading: Promise<LoadStatus> | null = null;
    let loadGeneration = 0;
    let isRetryingQuick = false;
    let isListKnown = false;
    let persisted: PersistedWindow = emptyPersistedWindow;

    /** Waits for Yak Quick and takes its list of installations once; a retry starts over. */
    function loadInstallations(): Promise<LoadStatus> {
        loading ??= (async (): Promise<LoadStatus> => {
            if ((await ensureQuickRunning(quickLink, options.startQuick)) === 'unavailable') return 'unavailable';
            const answer = await quickLink.installations();
            if ('error' in answer) return 'unavailable';
            applyAnswer(answer);
            return 'ready';
        })();
        return loading;
    }

    async function refreshInstallations(): Promise<void> {
        if (loading === null) return;
        if ((await loading) === 'unavailable') {
            void retryQuick();
            return;
        }
        const answer = await quickLink.installations();
        if (!('error' in answer)) applyAnswer(answer);
    }

    quickLink.onInstallationsChanged(() => void refreshInstallations());

    /** Takes a new list: tabs and stored data of installations that are gone are removed, then the window shows the active one. */
    function applyAnswer(answer: InstallationsAnswer): void {
        if ('error' in answer) return;
        const isFirstList = !isListKnown;
        isListKnown = true;
        const { removed } = installationSet.apply(answer);
        const knownIds = installationSet.all.map((installation) => installation.id);
        const gone = goneInstallations(removed, knownIds, [
            ...tabs.state.tabs.map((tab) => tab.installationId),
            ...Object.keys(persisted.installations),
        ]);
        const goneSet = new Set(gone);
        tabs.closeWhere((tab) => tab.installationId === null || goneSet.has(tab.installationId));
        for (const id of gone) void clearInstallationData(id);
        // A changed list may mean the person signed in: tabs that show "Signed out" try again.
        resumeSignedOut();
        persisted = dropUnknownInstallations(persisted, knownIds);
        savePersistedWindow(persisted);
        if (isFirstList) {
            // The saved installation is shown again; YAK_SHELL_URL points development at one installation.
            if (persisted.activeInstallation !== null) installationSet.switchTo(persisted.activeInstallation);
            const preferred = resolveAppUrl() === 'about:blank' ? null : installationSet.forOrigin(resolveAppUrl());
            if (preferred !== null) installationSet.switchTo(preferred.id);
        }
        showScope();
    }

    async function clearInstallationData(installationId: string): Promise<void> {
        const storage = session.fromPartition(installationPartition(installationId));
        await storage.clearStorageData().catch(() => undefined);
        await storage.clearCache().catch(() => undefined);
    }

    /** The strip and the shortcuts follow the active installation; an installation without tabs gets its home page. */
    function showScope(): void {
        const active = installationSet.active;
        tabs.setScope(active);
        emptyNotice.setVisible(isListKnown && active === null);
        if (active === null) return;
        const visible = tabs.scoped;
        if (visible.length === 0) {
            const installation = installationSet.get(active);
            if (installation !== null) tabs.open(new URL('/', installation.url).toString(), true, { installationId: active });
            return;
        }
        if (!visible.some((tab) => tab.id === tabs.state.activeId)) {
            tabs.activate(tabs.lastActiveFor(active) ?? visible[0].id);
        }
        for (const tab of visible) void startTab(tab);
    }

    function switchInstallation(installationId: string): void {
        if (installationSet.switchTo(installationId)) showScope();
    }

    const emptyNotice = new WebContentsView({ webPreferences: { sandbox: true, contextIsolation: true } });
    emptyNotice.setVisible(false);
    emptyNotice.webContents.on('will-navigate', (event, url) => {
        if (!url.startsWith('yak-notice:')) return;
        event.preventDefault();
        void quickLink.openConnect().catch(() => undefined);
    });
    void emptyNotice.webContents.loadFile(NOTICE_PAGE, { query: { notice: 'noInstallations', name: '' } });

    const tabStrip = new WebContentsView({
        webPreferences: {
            preload: path.join(__dirname, '../preload/tabstrip.js'),
        },
    });

    function layout(): void {
        const { width, height } = window.getContentBounds();
        tabStrip.setBounds({ x: 0, y: 0, width, height: TAB_STRIP_HEIGHT });
        emptyNotice.setBounds({ x: 0, y: TAB_STRIP_HEIGHT, width, height: height - TAB_STRIP_HEIGHT });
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

    function stripState(): StripState {
        return {
            tabs: withTabStatuses(tabs.scoped, tabStatuses),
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
        if (!isListKnown) return;
        let next: PersistedWindow = { ...persisted, activeInstallation: installationSet.active };
        for (const installation of installationSet.all) {
            if (tabs.state.tabs.some((tab) => tab.installationId === installation.id && !tab.preview)) {
                next = withInstallationTabs(next, installation.id, sameOriginTabs(tabs.serialize(installation.id), installation.url));
            }
        }
        persisted = next;
        savePersistedWindow(next);
    }

    // Closing the window hides it and keeps the tabs, unless the app is quitting; quitting writes the last change at once.
    let isQuitting = false;
    function prepareToQuit(): void {
        isQuitting = true;
        clearTimeout(saveTimer);
        saveNow();
    }
    app.on('before-quit', prepareToQuit);
    window.on('close', (event) => {
        if (decideWindowClose(isQuitting, process.platform) === 'hide') {
            event.preventDefault();
            window.hide();
        }
    });

    function clearRetry(tabId: number): void {
        retryStates.get(tabId)?.dispose();
        retryStates.delete(tabId);
    }

    /** Shows "does not answer" over the tab and loads the wanted page again after the next delay; a preview names its host. */
    function scheduleRetry(tabId: number, view: WebContentsView, wantedUrl: string, installation: Installation, isPreview: boolean): void {
        const state = retryStates.get(tabId) ?? new RetryState();
        retryStates.set(tabId, state);
        const seconds = state.failed(() => {
            if (!view.webContents.isDestroyed()) void view.webContents.loadURL(wantedUrl).catch(() => undefined);
        });
        const extraQuery: Record<string, string> = { seconds: String(seconds) };
        if (isPreview) extraQuery.name = new URL(wantedUrl).host;
        showNotice(tabId, 'doesNotAnswer', installation, extraQuery);
    }

    function removeNotice(tabId: number): void {
        const notice = noticeViews.get(tabId);
        if (notice === undefined) return;
        noticeViews.delete(tabId);
        noticeKinds.delete(tabId);
        window.contentView.removeChildView(notice);
        notice.webContents.close();
        if (tabId === activeTabId) views.get(tabId)?.webContents.focus();
    }

    /** A local page over the tab; it has no preload and no Node, and its buttons are yak-notice: links caught here. */
    function showNotice(tabId: number, page: NoticePage, installation: Installation | null, extraQuery: Record<string, string> = {}): void {
        if (!tabs.state.tabs.some((tab) => tab.id === tabId)) return;
        removeNotice(tabId);
        const notice = new WebContentsView({ webPreferences: { sandbox: true, contextIsolation: true } });
        noticeViews.set(tabId, notice);
        noticeKinds.set(tabId, page);
        window.contentView.addChildView(notice);
        layout();
        notice.setVisible(tabId === activeTabId);
        if (tabId === activeTabId) notice.webContents.focus();
        notice.webContents.on('will-navigate', (event, url) => {
            if (!url.startsWith('yak-notice:')) return;
            event.preventDefault();
            void handleNoticeAction(tabId, url.slice('yak-notice:'.length));
        });
        const name = installation?.name ?? '';
        void notice.webContents.loadFile(NOTICE_PAGE, { query: { notice: page, name, ...extraQuery } });
    }

    function installationOfTab(tabId: number): Installation | null {
        return installationSet.get(tabs.state.tabs.find((tab) => tab.id === tabId)?.installationId ?? null);
    }

    function noticeEntries(): { tabId: number; installationId: string | null; page: NoticePage }[] {
        return [...noticeKinds].map(([tabId, page]) => ({
            tabId,
            page,
            installationId: tabs.state.tabs.find((tab) => tab.id === tabId)?.installationId ?? null,
        }));
    }

    /** Loads the wanted path again, which signs the tab in with a fresh code when the login page comes back. */
    function resumeTab(tabId: number, keepRedeemWindow = false): void {
        removeNotice(tabId);
        const view = views.get(tabId);
        const installation = installationOfTab(tabId);
        if (view === undefined || installation === null) return;
        const previous = signInStates.get(tabId) ?? initialSignInState;
        const wanted = safeWantedPath(previous.wantedPath, installation.url);
        signInStates.set(tabId, { ...(keepRedeemWindow ? previous : initialSignInState), wantedPath: wanted });
        void view.webContents.loadURL(new URL(wanted, installation.url).toString());
    }

    function resumeSignedOut(installationId?: string): void {
        for (const tabId of tabsShowing(noticeEntries(), ['signedOut'], installationId)) resumeTab(tabId);
    }

    /** The notice of a redeem that failed; a missing Yak Quick is started again rather than only reported. */
    function showSignInNotice(tabId: number, notice: Notice, installation: Installation | null): void {
        showNotice(tabId, pageForNotice(notice), installation);
        if (notice === 'quickUnavailable') void retryQuick();
    }

    /** The tabs that waited for a redeem load their page when it worked and show the owner's notice when it did not. */
    function settleWaiting(tabIds: number[], outcome: Notice | null): void {
        for (const tabId of tabIds) {
            if (outcome === null) resumeTab(tabId, true);
            else showSignInNotice(tabId, outcome, installationOfTab(tabId));
        }
    }

    /** `outcome` is null when the redeem worked, else the notice the owner shows. */
    function endFlight(installationId: string, tabId: number, outcome: Notice | null): void {
        const waiting = redeemQueue.finish(installationId, tabId);
        if (waiting !== null) settleWaiting(waiting, outcome);
    }

    /** Starts Yak Quick again and restarts every tab that shows the same notice. */
    async function retryQuick(): Promise<void> {
        if (isRetryingQuick) return;
        isRetryingQuick = true;
        try {
            loading = null;
            loadGeneration += 1;
            const affected = (): number[] => tabsShowing(noticeEntries(), ['quickDidNotStart', 'startingQuick']);
            for (const tabId of affected()) showNotice(tabId, 'startingQuick', installationOfTab(tabId));
            const status = await loadInstallations();
            for (const tabId of affected()) {
                removeNotice(tabId);
                if (status === 'unavailable') showNotice(tabId, 'quickDidNotStart', installationOfTab(tabId));
                else if (views.has(tabId)) resumeTab(tabId);
            }
            if (status === 'ready') {
                for (const tab of tabs.scoped) void startTab(tab);
            }
        } finally {
            isRetryingQuick = false;
        }
    }

    async function handleNoticeAction(tabId: number, action: string): Promise<void> {
        const record = tabs.state.tabs.find((tab) => tab.id === tabId);
        if (record === undefined) return;
        if (action === 'signIn') {
            // The installations change that follows a sign-in resumes the tabs; resuming here would run before the person signed in.
            void quickLink.openConnect().catch(() => undefined);
            return;
        }
        if (action !== 'retry') return;
        const page = noticeKinds.get(tabId);
        if (page === 'doesNotAnswer') {
            retryStates.get(tabId)?.retryNow();
            return;
        }
        if (page === 'quickDidNotStart' || page === 'startingQuick') {
            void retryQuick();
        } else {
            resumeTab(tabId);
        }
    }

    /** Signs a tab in when it lands on the installation's login page, once per thirty seconds and one redeem at a time. */
    function watchSignIn(tabId: number, view: WebContentsView, installation: Installation): void {
        signInStates.set(tabId, initialSignInState);
        let loginHandled = false;
        const state = (): TabSignInState => signInStates.get(tabId) ?? initialSignInState;

        const onLanding = (url: string): void => {
            const event = eventForNavigation(state(), url, installation.url);
            if (event === null) return;
            if (event.kind === 'landedElsewhere') {
                loginHandled = false;
                endFlight(installation.id, tabId, null);
                if (['couldNotSignIn', 'signedOut'].includes(noticeKinds.get(tabId) ?? '')) removeNotice(tabId);
                return;
            }
            if (event.kind === 'landedOnLogin') {
                if (loginHandled) return;
                loginHandled = true;
            }
            const now = Date.now();
            const decision = decideSignIn(state(), event, now);
            if (decision.action === 'showNotice') {
                endFlight(installation.id, tabId, decision.notice);
                showSignInNotice(tabId, decision.notice, installation);
            } else if (decision.action === 'redeem') {
                signInStates.set(tabId, markRedeemed(state(), now));
                if (redeemQueue.request(installation.id, tabId) === 'wait') return;
                beginRedeem(decision.path);
            }
        };

        const beginRedeem = (path: string): void => {
            void sessionKeeper
                .redeem(view, installation, path)
                .then((notice) => {
                    if (notice === null) return;
                    endFlight(installation.id, tabId, notice);
                    showSignInNotice(tabId, notice, installation);
                })
                .catch(() => {
                    endFlight(installation.id, tabId, 'couldNotSignIn');
                    showSignInNotice(tabId, 'couldNotSignIn', installation);
                });
        };
        // A waiter that inherits a closed owner's flight redeems for its own wanted path.
        redeemStarters.set(tabId, () => beginRedeem(safeWantedPath(state().wantedPath, installation.url)));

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

    function createView(tab: TabRecord, installation: Installation): void {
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
        views.set(tab.id, view);
        window.contentView.addChildView(view);
        layout();
        view.setVisible(tab.id === activeTabId);
        if (!isPreview) watchSignIn(tab.id, view, installation);
        const kind: TabKind = isPreview ? 'preview' : 'installation';
        const current = (): Installation => installationSet.get(installationId) ?? installation;
        const routeOf = (trigger: 'redirect' | 'click' | 'open', url: string) =>
            routeLink(kind, trigger, url, { origin: current().url, previewHostSuffix: current().previewHostSuffix });

        view.webContents.on('page-title-updated', (_event, title) => tabs.setTitle(tab.id, title));
        view.webContents.on('did-navigate', (_event, url) => {
            // Each page load sets its own dot; the last page's does not carry over.
            if (tabStatuses.delete(tab.id)) pushState(tabs.state);
            tabs.setUrl(tab.id, tabUrlFor(url, signInStates.get(tab.id) ?? initialSignInState, installation.url));
            if (tab.id === activeTabId) pushNavState();
            // A committed navigation is a real answer; a refused load ends in did-finish-load with no navigation.
            retryStates.get(tab.id)?.succeeded();
            if (noticeKinds.get(tab.id) === 'doesNotAnswer') removeNotice(tab.id);
        });
        view.webContents.on('did-navigate-in-page', (_event, url) => {
            tabs.setUrl(tab.id, url);
            if (tab.id === activeTabId) pushNavState();
        });

        // A page that fails to load waits for Yak behind a notice and retries on a schedule; a failed full load never keeps the old page.
        // A redeem is a POST that sign-in owns, so its failure is never retried here.
        view.webContents.on('did-fail-load', (_event, errorCode, _description, validatedUrl, isMainFrame) => {
            if (!isMainFrame || decideLoadFailure(errorCode) === 'ignore') return;
            if (new URL(validatedUrl, installation.url).pathname === '/desktop/session') return;
            scheduleRetry(tab.id, view, validatedUrl, current(), isPreview);
        });
        view.webContents.once('destroyed', () => clearRetry(tab.id));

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
        const routeNavigation = (trigger: 'redirect' | 'click') => (event: { preventDefault(): void }, url: string): void => {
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
        // A subframe may not navigate off-origin either; it is blocked, never handed to the system.
        view.webContents.on('will-frame-navigate', (event) => {
            if (event.isMainFrame || event.url.startsWith('about:') || routeOf('redirect', event.url) === 'stay') return;
            event.preventDefault();
        });

        view.webContents.setWindowOpenHandler((details) => {
            openRoute(current(), routeOf('open', details.url) as 'tab' | 'previewTab' | 'external', details.url, details.disposition !== 'background-tab');
            return { action: 'deny' };
        });

        void view.webContents.loadURL(isPreview ? tab.url : restoredTabUrl(tab.url, installation.url));
        if (tab.id === activeTabId) view.webContents.focus();
    }

    async function startTab(tab: TabRecord): Promise<void> {
        const stillShown = (): boolean => tabs.scoped.some((candidate) => candidate.id === tab.id);
        if (views.has(tab.id) || !stillShown()) return;
        const pendingTimer = setTimeout(() => {
            const page = quickStartNotice('pending');
            if (page !== null && !views.has(tab.id)) showNotice(tab.id, page, null);
        }, 400);
        const generation = loadGeneration;
        const status = await loadInstallations();
        clearTimeout(pendingTimer);
        // A retry started a newer attempt: this answer is stale.
        if (generation !== loadGeneration || !stillShown() || views.has(tab.id)) return;
        const page = quickStartNotice(status === 'ready' ? 'running' : 'unavailable');
        if (page !== null) {
            showNotice(tab.id, page, null);
            return;
        }
        removeNotice(tab.id);
        const installation = installationSet.get(tab.installationId);
        if (installation !== null) createView(tab, installation);
    }

    const tabs = new TabManager({
        onTabAdded(tab) {
            void startTab(tab);
        },

        onTabRemoved(id) {
            clearRetry(id);
            removeNotice(id);
            const dropped = redeemQueue.drop(id);
            redeemStarters.delete(id);
            if (dropped?.nextOwnerTabId != null) redeemStarters.get(dropped.nextOwnerTabId)?.();
            const view = views.get(id);
            if (view === undefined) return;
            views.delete(id);
            tabStatuses.delete(id);
            signInStates.delete(id);
            window.contentView.removeChildView(view);
            view.webContents.close();
        },

        onActiveChanged(id) {
            activeTabId = id;
            for (const [tabId, view] of [...views, ...noticeViews]) {
                view.setVisible(tabId === id);
            }
            const active = id === null ? null : (noticeViews.get(id) ?? views.get(id));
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

    window.contentView.addChildView(emptyNotice);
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
    ipcMain.on('desktop:restart-to-update', (event) => {
        if (!isBridgeSender(senderOf(event)) || updateReadyVersion === null) return;
        // The installer closes every window before before-quit fires; a close with isQuitting still false would only hide the window.
        prepareToQuit();
        options.restartToUpdate();
    });

    function announceUpdateReady(version: string): void {
        updateReadyVersion = version;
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
        if (typeof id === 'string') switchInstallation(id);
    });

    function navigateActiveTab(direction: 'back' | 'forward'): void {
        const history = activeView()?.webContents.navigationHistory;
        if (direction === 'back' && history?.canGoBack()) history.goBack();
        if (direction === 'forward' && history?.canGoForward()) history.goForward();
    }

    ipcMain.on('tabs:back', () => navigateActiveTab('back'));
    ipcMain.on('tabs:forward', () => navigateActiveTab('forward'));

    /** Focuses an open tab of the installation already on this path and query, else opens one. */
    function openOrFocusTab(installation: Installation, url: string): void {
        const wanted = new URL(url);
        const existing = tabs.state.tabs.find((tab) => {
            if (tab.installationId !== installation.id || tab.preview) return false;
            try {
                const open = new URL(tab.url);
                return open.pathname === wanted.pathname && open.search === wanted.search;
            } catch {
                return false;
            }
        });
        if (existing !== undefined) {
            tabs.activate(existing.id);
        } else {
            tabs.open(url, true, { installationId: installation.id });
        }
    }

    /** A link from Yak Quick is untrusted: it needs a known installation and a plain path on that installation's origin. */
    async function openDeepLink(url: string): Promise<void> {
        const link = parseDeepLink(url);
        if (link === null) return;
        if ((await loadInstallations()) !== 'ready') return;
        if (installationSet.get(link.installation) === null) {
            await refreshInstallations();
        }
        const installation = installationSet.get(link.installation);
        if (installation === null) return;
        // An installation without tabs gets the linked page as its first tab instead of its home page.
        const hadTabs = tabs.state.tabs.some((tab) => tab.installationId === installation.id);
        if (hadTabs) switchInstallation(installation.id);
        openOrFocusTab(installation, deepLinkTarget(link, installation.url));
        if (!hadTabs) switchInstallation(installation.id);
        window.show();
        app.focus({ steal: true });
    }

    function restore(saved: PersistedWindow): void {
        persisted = saved;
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
        for (const tab of visible) void startTab(tab);
    }

    return {
        window,
        tabs,
        restore,
        newTab,
        openDeepLink,
        reloadActiveTab() {
            const { activeId } = tabs.state;
            if (activeId !== null) views.get(activeId)?.webContents.reload();
        },
        navigateActiveTab,
        announceUpdateReady,
    };
}
