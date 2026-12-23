import type { NavigationEntry } from 'electron';
import type { TabStatus } from '../bridge';

export const SLEEP_AFTER_MS = 10 * 60_000;
const CHECK_INTERVAL_MS = 60_000;

/** The page says itself whether it holds something of the person; a page that does not know the question stays awake. */
const CAN_SLEEP_SCRIPT = 'typeof yakCanSleep === "function" && yakCanSleep() === true';

/** Where a sleeping tab was, so that Back and Forward still work once it is awake. */
export type SleepingHistory = { entries: NavigationEntry[]; index: number };

/** What sleeping needs from a tab's `WebContentsView`. */
export type SleepView = {
    webContents: {
        isDestroyed(): boolean;
        isCrashed(): boolean;
        isLoadingMainFrame(): boolean;
        isCurrentlyAudible(): boolean;
        isDevToolsOpened(): boolean;
        executeJavaScript(code: string): Promise<unknown>;
        close(options: { waitForBeforeUnload: boolean }): void;
        once(event: 'destroyed' | 'will-prevent-unload', listener: () => void): unknown;
        removeListener(event: 'destroyed', listener: () => void): unknown;
        navigationHistory: { getAllEntries(): NavigationEntry[]; getActiveIndex(): number };
    };
};

export type TabSleeperDependencies = {
    /** The tabs that may sleep by their kind: a preview runs somebody's own app, so it never does. */
    tabIds(): number[];
    viewOf(tabId: number): SleepView | undefined;
    activeTabId(): number | null;
    statusOf(tabId: number): TabStatus;
    hasNotice(tabId: number): boolean;
    now(): number;
    /** The page is gone and its memory is free; the tab stays in the strip. */
    onAsleep(tabId: number): void;
};

/** Unloads the page of a tab that nobody looked at for ten minutes. The tab keeps its place, title and dot, and loads again when it is shown. */
export class TabSleeper {
    private readonly hiddenSince = new Map<number, number>();
    private readonly asleep = new Map<number, SleepingHistory>();
    private readonly closing = new Set<number>();
    private timer: ReturnType<typeof setInterval> | null = null;

    constructor(private readonly dependencies: TabSleeperDependencies) {}

    start(): void {
        this.timer ??= setInterval(() => void this.check(), CHECK_INTERVAL_MS);
    }

    stop(): void {
        if (this.timer !== null) clearInterval(this.timer);
        this.timer = null;
    }

    isAsleep(tabId: number): boolean {
        return this.asleep.has(tabId);
    }

    /** The person looks at the tab, so its ten minutes start over. */
    shown(tabId: number): void {
        this.hiddenSince.delete(tabId);
    }

    /** The history of a sleeping tab, which counts as awake from here on; undefined when it was not asleep. */
    wake(tabId: number): SleepingHistory | undefined {
        const history = this.asleep.get(tabId);
        this.asleep.delete(tabId);
        return history;
    }

    forget(tabId: number): void {
        this.hiddenSince.delete(tabId);
        this.asleep.delete(tabId);
        this.closing.delete(tabId);
    }

    async check(): Promise<void> {
        const now = this.dependencies.now();
        await Promise.all(
            this.dependencies.tabIds().map(async (tabId) => {
                if (tabId === this.dependencies.activeTabId()) return;
                const hiddenSince = this.hiddenSince.get(tabId);
                if (hiddenSince === undefined) {
                    this.hiddenSince.set(tabId, now);
                } else if (now - hiddenSince >= SLEEP_AFTER_MS) {
                    await this.trySleep(tabId);
                }
            }),
        );
    }

    /** The view of a tab that has nothing going on. A thread that works stays awake, because its dot must change when it needs the person. */
    private idleView(tabId: number): SleepView | undefined {
        const { dependencies } = this;
        const view = dependencies.viewOf(tabId);
        if (view === undefined || view.webContents.isDestroyed() || this.closing.has(tabId)) return undefined;
        const { webContents } = view;
        const isBusy =
            tabId === dependencies.activeTabId() ||
            dependencies.hasNotice(tabId) ||
            dependencies.statusOf(tabId) === 'working' ||
            webContents.isCrashed() ||
            webContents.isLoadingMainFrame() ||
            webContents.isCurrentlyAudible() ||
            webContents.isDevToolsOpened();
        return isBusy ? undefined : view;
    }

    private async trySleep(tabId: number): Promise<void> {
        const view = this.idleView(tabId);
        if (view === undefined) return;
        const canSleep = await view.webContents.executeJavaScript(CAN_SLEEP_SCRIPT).catch(() => false);
        // The person may have come back while the page answered.
        if (canSleep !== true || this.idleView(tabId) !== view || !this.hiddenSince.has(tabId)) return;

        const { webContents } = view;
        const history = { entries: webContents.navigationHistory.getAllEntries(), index: webContents.navigationHistory.getActiveIndex() };
        this.closing.add(tabId);
        const onDestroyed = (): void => {
            if (!this.closing.delete(tabId)) return;
            this.hiddenSince.delete(tabId);
            this.asleep.set(tabId, history);
            this.dependencies.onAsleep(tabId);
        };
        webContents.once('will-prevent-unload', () => {
            // A form with unsaved changes refused. It is asked again after another ten minutes, with the history it has then.
            webContents.removeListener('destroyed', onDestroyed);
            this.closing.delete(tabId);
            this.hiddenSince.delete(tabId);
        });
        webContents.once('destroyed', onDestroyed);
        webContents.close({ waitForBeforeUnload: true });
    }
}

/**
 * The history a waking tab loads. The tab's own address wins over the saved one, since a link may have moved it while it
 * slept. The saved page state is left out: with it the page would draw what it knew before it slept.
 */
export function historyForWake(history: SleepingHistory, url: string): SleepingHistory {
    return {
        index: history.index,
        entries: history.entries.map((entry, index) => ({ title: entry.title, url: index === history.index ? url : entry.url })),
    };
}
