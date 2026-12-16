import { decideWindowVisibility, type InstallationsState } from '../windowClose';
import { goneInstallations, type InstallationSet } from './InstallationSet';
import { dropUnknownInstallations, type PersistedWindow } from '../persistence';
import type { Installation, InstallationsAnswer } from '../quick/QuickLink';
import { quickStartNotice, tabsShowing, type NoticePage } from '../signIn/signInPolicy';
import type { TabManager, TabRecord } from '../TabManager';

export type LoadStatus = 'ready' | 'unavailable';

export type InstallationsDependencies = {
    quick: { installations(): Promise<InstallationsAnswer> };
    ensureQuickRunning(): Promise<'running' | 'unavailable'>;
    installationSet: InstallationSet;
    tabs: Pick<TabManager, 'state' | 'closeWhere' | 'setScope' | 'scoped' | 'open' | 'activate' | 'lastActiveFor'>;
    /** The last saved window; the controller reads it and writes the list that survives a change of installations. */
    persistence: { current: PersistedWindow };
    savePersistedWindow(window: PersistedWindow): void;
    notices: {
        show(tabId: number, page: NoticePage, installation: Installation | null): void;
        remove(tabId: number): void;
        entries(): { tabId: number; installationId: string | null; page: NoticePage }[];
    };
    resumeTab(tabId: number): void;
    resumeSignedOut(): void;
    hasView(tabId: number): boolean;
    createView(tab: TabRecord, installation: Installation): void;
    clearInstallationData(installationId: string): Promise<void>;
    /** Brings the main window on screen; `steal` also takes the focus from the connect window or the browser. `isRequired` marks a show the person must see (an error, or the first installation after onboarding). */
    showWindow(options: { steal: boolean; isRequired: boolean }): void;
    hideWindow(): void;
    /** Asks Yak Quick to show its connect window. */
    openConnect(): void;
    /** The address `YAK_SHELL_URL` points development at, or `about:blank`. */
    appUrl(): string;
};

/** Yak Quick's list of installations: loading it, applying a change, and what each tab shows meanwhile. */
export class InstallationsController {
    isListKnown = false;
    state: InstallationsState = 'pending';
    private lastCount: number | null = null;
    private loading: Promise<LoadStatus> | null = null;
    private loadGeneration = 0;
    private isRetryingQuick = false;
    private isStoreUnreadable = false;

    constructor(private readonly dependencies: InstallationsDependencies) {}

    /** Waits for Yak Quick and takes its list of installations once; a retry starts over. */
    load(): Promise<LoadStatus> {
        this.loading ??= (async (): Promise<LoadStatus> => {
            if ((await this.dependencies.ensureQuickRunning()) === 'unavailable') return this.markUnavailable();
            const answer = await this.dependencies.quick.installations();
            this.isStoreUnreadable = !('error' in answer) && answer.isStoreReadable === false;
            if ('error' in answer || this.isStoreUnreadable) return this.markUnavailable();
            this.state = 'ready';
            this.applyAnswer(answer);
            return 'ready';
        })();
        return this.loading;
    }

    /** The error notice is on a hidden window until now, so the window shows. */
    private markUnavailable(): 'unavailable' {
        this.state = 'unavailable';
        this.dependencies.showWindow({ steal: false, isRequired: true });
        return 'unavailable';
    }

    /** The window shows with an installation, and stays hidden behind Yak Quick's connect window without one. */
    private applyWindowVisibility(count: number): void {
        const previousCount = this.lastCount;
        const wasEmpty = previousCount === 0;
        const isFirstOrChanged = this.lastCount === null || wasEmpty || count === 0;
        this.lastCount = count;
        const decision = decideWindowVisibility({ installationsState: this.state, count });
        if (decision === 'hidden-connect') {
            this.dependencies.hideWindow();
            // Only the change into an empty list opens it; a repeated empty answer leaves an open or closed connect window as it is.
            if (!wasEmpty) this.dependencies.openConnect();
        } else if (decision === 'show' && isFirstOrChanged) {
            this.dependencies.showWindow({ steal: wasEmpty, isRequired: wasEmpty });
        }
    }

    /** Yak Quick said the list changed. */
    async refresh(): Promise<void> {
        if (this.loading === null) return;
        if ((await this.loading) === 'unavailable') {
            void this.retryQuick();
            return;
        }
        const answer = await this.dependencies.quick.installations();
        if (!('error' in answer)) this.applyAnswer(answer);
    }

    /** Takes a new list: tabs and stored data of installations that are gone are removed, then the window shows the active one. */
    applyAnswer(answer: InstallationsAnswer): void {
        if ('error' in answer) return;
        const { dependencies } = this;
        const { installationSet, tabs, persistence } = dependencies;
        // A list from a store that could not be read is empty without anything being unpaired: it changes nothing.
        if (answer.isStoreReadable === false) return;
        const isFirstList = !this.isListKnown;
        this.isListKnown = true;
        const { removed } = installationSet.apply(answer);
        const knownIds = installationSet.all.map((installation) => installation.id);
        const gone = goneInstallations(removed, knownIds, [
            ...tabs.state.tabs.map((tab) => tab.installationId),
            ...Object.keys(persistence.current.installations),
        ]);
        const goneSet = new Set(gone);
        tabs.closeWhere((tab) => tab.installationId === null || goneSet.has(tab.installationId));
        // A readable list is the truth: every installation that is gone loses its stored data, including one unpaired while the shell was closed.
        for (const id of gone) void dependencies.clearInstallationData(id);
        // A changed list may mean the person signed in: tabs that show "Signed out" try again.
        dependencies.resumeSignedOut();
        persistence.current = dropUnknownInstallations(persistence.current, knownIds);
        dependencies.savePersistedWindow(persistence.current);
        if (isFirstList) {
            // The saved installation is shown again; YAK_SHELL_URL points development at one installation.
            if (persistence.current.activeInstallation !== null) installationSet.switchTo(persistence.current.activeInstallation);
            const preferred = dependencies.appUrl() === 'about:blank' ? null : installationSet.forOrigin(dependencies.appUrl());
            if (preferred !== null) installationSet.switchTo(preferred.id);
        }
        this.showScope();
        this.applyWindowVisibility(knownIds.length);
    }

    /** The strip and the shortcuts follow the active installation; an installation without tabs gets its home page. */
    showScope(): void {
        const { installationSet, tabs } = this.dependencies;
        const active = installationSet.active;
        tabs.setScope(active);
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
        for (const tab of visible) void this.startTab(tab);
    }

    switchInstallation(installationId: string): void {
        if (this.dependencies.installationSet.switchTo(installationId)) this.showScope();
    }

    /** Starts Yak Quick again and restarts every tab that shows the same notice. */
    async retryQuick(): Promise<void> {
        if (this.isRetryingQuick) return;
        this.isRetryingQuick = true;
        const { notices } = this.dependencies;
        try {
            this.loading = null;
            this.loadGeneration += 1;
            const affected = (): number[] => tabsShowing(notices.entries(), ['quickDidNotStart', 'quickStoreUnreadable', 'startingQuick']);
            for (const tabId of affected()) notices.show(tabId, 'startingQuick', this.installationOfTab(tabId));
            const status = await this.load();
            for (const tabId of affected()) {
                notices.remove(tabId);
                if (status === 'unavailable') notices.show(tabId, this.unavailablePage(), this.installationOfTab(tabId));
                else if (this.dependencies.hasView(tabId)) this.dependencies.resumeTab(tabId);
            }
            if (status === 'ready') {
                for (const tab of this.dependencies.tabs.scoped) void this.startTab(tab);
            }
        } finally {
            this.isRetryingQuick = false;
        }
    }

    /** Gives a tab its page once Yak Quick has answered, and a notice while it has not. */
    async startTab(tab: TabRecord): Promise<void> {
        const { dependencies } = this;
        const stillShown = (): boolean => dependencies.tabs.scoped.some((candidate) => candidate.id === tab.id);
        if (dependencies.hasView(tab.id) || !stillShown()) return;
        const pendingTimer = setTimeout(() => {
            const page = quickStartNotice('pending');
            if (page !== null && !dependencies.hasView(tab.id)) dependencies.notices.show(tab.id, page, null);
        }, 400);
        const generation = this.loadGeneration;
        const status = await this.load();
        clearTimeout(pendingTimer);
        // A retry started a newer attempt: this answer is stale.
        if (generation !== this.loadGeneration || !stillShown() || dependencies.hasView(tab.id)) return;
        const page = status === 'ready' ? quickStartNotice('running') : this.unavailablePage();
        if (page !== null) {
            dependencies.notices.show(tab.id, page, null);
            return;
        }
        dependencies.notices.remove(tab.id);
        const installation = dependencies.installationSet.get(tab.installationId);
        if (installation !== null) dependencies.createView(tab, installation);
    }

    /** Yak Quick runs but could not read its installations: opening Yak Quick helps, starting it again does not. */
    private unavailablePage(): 'quickDidNotStart' | 'quickStoreUnreadable' {
        return this.isStoreUnreadable ? 'quickStoreUnreadable' : 'quickDidNotStart';
    }

    private installationOfTab(tabId: number): Installation | null {
        return this.dependencies.installationSet.get(this.dependencies.tabs.state.tabs.find((tab) => tab.id === tabId)?.installationId ?? null);
    }
}
