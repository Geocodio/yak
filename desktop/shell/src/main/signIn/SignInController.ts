import type { Installation } from '../quick/QuickLink';
import {
    decideSignIn,
    eventForNavigation,
    initialSignInState,
    markRedeemed,
    observeStart,
    pageForNotice,
    RedeemQueue,
    safeWantedPath,
    tabsShowing,
    type Notice,
    type NoticePage,
    type TabSignInState,
} from './signInPolicy';

/** What sign-in needs from a tab's `WebContentsView`. */
export type SignInView = {
    webContents: {
        // eslint-disable-next-line @typescript-eslint/no-explicit-any
        on(event: string, listener: (...args: any[]) => void): unknown;
        loadURL(url: string, options?: { postData: { type: 'rawData'; bytes: Buffer }[]; extraHeaders: string }): Promise<void>;
    };
};

export type SignInDependencies = {
    notices: {
        show(tabId: number, page: NoticePage, installation: Installation | null): void;
        remove(tabId: number): void;
        kindOf(tabId: number): NoticePage | undefined;
        entries(): { tabId: number; installationId: string | null; page: NoticePage }[];
    };
    redeem(view: SignInView, installation: Installation, path: string): Promise<Notice | null>;
    retryQuick(): void;
    viewOf(tabId: number): SignInView | undefined;
    installationOfTab(tabId: number): Installation | null;
    now(): number;
};

/** Signs tabs in with a code from Yak Quick, once per thirty seconds and one redeem at a time per installation. */
export class SignInController {
    private readonly states = new Map<number, TabSignInState>();
    private readonly starters = new Map<number, () => void>();
    // A flight that never lands fails every tab it held; the starters let a waiter take over a closed owner's flight.
    private readonly queue = new RedeemQueue((_installationId, tabIds) => this.settleWaiting(tabIds, 'couldNotSignIn'));

    constructor(private readonly dependencies: SignInDependencies) {}

    stateOf(tabId: number): TabSignInState {
        return this.states.get(tabId) ?? initialSignInState;
    }

    forgetState(tabId: number): void {
        this.states.delete(tabId);
    }

    /** A closed tab leaves its flight; the next waiter takes it over. */
    dropFlight(tabId: number): void {
        this.leaveFlight(tabId);
        this.starters.delete(tabId);
    }

    private leaveFlight(tabId: number): void {
        const dropped = this.queue.drop(tabId);
        if (dropped?.nextOwnerTabId != null) this.starters.get(dropped.nextOwnerTabId)?.();
    }

    /** Loads the wanted path again, which signs the tab in with a fresh code when the login page comes back. */
    resumeTab(tabId: number, keepRedeemWindow = false): void {
        const { dependencies } = this;
        dependencies.notices.remove(tabId);
        const view = dependencies.viewOf(tabId);
        const installation = dependencies.installationOfTab(tabId);
        if (view === undefined || installation === null) return;
        const previous = this.stateOf(tabId);
        const wanted = safeWantedPath(previous.wantedPath, installation.url);
        // The load below ends a redeem that is still on its way, so nothing would land to end its flight.
        this.leaveFlight(tabId);
        this.states.set(tabId, { ...(keepRedeemWindow ? previous : initialSignInState), wantedPath: wanted });
        void view.webContents.loadURL(new URL(wanted, installation.url).toString());
    }

    resumeSignedOut(installationId?: string): void {
        for (const tabId of tabsShowing(this.dependencies.notices.entries(), ['signedOut'], installationId)) this.resumeTab(tabId);
    }

    /** The notice of a redeem that failed; a missing Yak Quick is started again rather than only reported. */
    private showSignInNotice(tabId: number, notice: Notice, installation: Installation | null): void {
        this.dependencies.notices.show(tabId, pageForNotice(notice), installation);
        if (notice === 'quickUnavailable') this.dependencies.retryQuick();
    }

    /** The tabs that waited for a redeem load their page when it worked and show the owner's notice when it did not. */
    private settleWaiting(tabIds: number[], outcome: Notice | null): void {
        for (const tabId of tabIds) {
            if (outcome === null) this.resumeTab(tabId, true);
            else this.showSignInNotice(tabId, outcome, this.dependencies.installationOfTab(tabId));
        }
    }

    /** `outcome` is null when the redeem worked, else the notice the owner shows. */
    private endFlight(installationId: string, tabId: number, outcome: Notice | null): void {
        const waiting = this.queue.finish(installationId, tabId);
        if (waiting !== null) this.settleWaiting(waiting, outcome);
    }

    /** Signs a tab in when it lands on the installation's login page. */
    watch(tabId: number, view: SignInView, installation: Installation): void {
        const { dependencies } = this;
        this.states.set(tabId, initialSignInState);
        let loginHandled = false;

        const onLanding = (url: string): void => {
            const event = eventForNavigation(this.stateOf(tabId), url, installation.url);
            if (event === null) return;
            if (event.kind === 'landedElsewhere') {
                loginHandled = false;
                this.endFlight(installation.id, tabId, null);
                if (['couldNotSignIn', 'signedOut'].includes(dependencies.notices.kindOf(tabId) ?? '')) dependencies.notices.remove(tabId);
                return;
            }
            if (event.kind === 'landedOnLogin') {
                if (loginHandled) return;
                loginHandled = true;
            }
            const now = dependencies.now();
            const decision = decideSignIn(this.stateOf(tabId), event, now);
            if (decision.action === 'showNotice') {
                this.endFlight(installation.id, tabId, decision.notice);
                this.showSignInNotice(tabId, decision.notice, installation);
            } else if (decision.action === 'redeem') {
                this.states.set(tabId, markRedeemed(this.stateOf(tabId), now));
                if (this.queue.request(installation.id, tabId) === 'wait') return;
                beginRedeem(decision.path);
            }
        };

        const beginRedeem = (path: string): void => {
            void dependencies
                .redeem(view, installation, path)
                .then((notice) => {
                    if (notice === null) return;
                    this.endFlight(installation.id, tabId, notice);
                    this.showSignInNotice(tabId, notice, installation);
                })
                .catch(() => {
                    this.endFlight(installation.id, tabId, 'couldNotSignIn');
                    this.showSignInNotice(tabId, 'couldNotSignIn', installation);
                });
        };
        // A waiter that inherits a closed owner's flight redeems for its own wanted path.
        this.starters.set(tabId, () => beginRedeem(safeWantedPath(this.stateOf(tabId).wantedPath, installation.url)));

        view.webContents.on('did-start-navigation', (details: { isMainFrame: boolean; isSameDocument: boolean; url: string }) => {
            if (!details.isMainFrame || details.isSameDocument) return;
            loginHandled = false;
            this.states.set(tabId, observeStart(this.stateOf(tabId), details.url, installation.url));
        });
        view.webContents.on('did-redirect-navigation', (details: { isMainFrame: boolean; url: string }) => {
            if (details.isMainFrame) onLanding(details.url);
        });
        view.webContents.on('did-navigate', (_event: unknown, url: string) => onLanding(url));
    }
}
