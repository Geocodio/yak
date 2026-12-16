import { decideLoadFailure } from './retrySchedule';
import { RetryState } from '../retry/RetryState';
import type { NoticePage } from '../signIn/signInPolicy';

/** What the watcher needs from a tab's `WebContentsView`. */
export type WatchedView = {
    webContents: {
        // eslint-disable-next-line @typescript-eslint/no-explicit-any
        on(event: string, listener: (...args: any[]) => void): unknown;
        once(event: 'destroyed', listener: () => void): unknown;
        isDestroyed(): boolean;
        loadURL(url: string): Promise<unknown>;
    };
};

export type LoadWatcherDependencies = {
    showNotice(tabId: number, page: NoticePage, installation: { name: string } | null, extraQuery: Record<string, string>): void;
    removeNotice(tabId: number): void;
    noticeKindOf(tabId: number): NoticePage | undefined;
    createRetryState?: () => RetryState;
};

/**
 * A page that fails to load waits for Yak behind a notice and retries on a schedule; a failed full load never keeps
 * the old page. A navigation that commits is a real answer: it clears the notice and the schedule.
 */
export class LoadWatcher {
    private readonly retryStates = new Map<number, RetryState>();

    constructor(private readonly dependencies: LoadWatcherDependencies) {}

    clear(tabId: number): void {
        this.retryStates.get(tabId)?.dispose();
        this.retryStates.delete(tabId);
    }

    retryNow(tabId: number): void {
        this.retryStates.get(tabId)?.retryNow();
    }

    /** `current` returns the installation as it is now; `installation` is the one the view was made for. */
    watch(tabId: number, view: WatchedView, installation: { url: string }, current: () => { name: string }, isPreview: boolean): void {
        const { dependencies } = this;
        view.webContents.on('did-navigate', () => {
            this.retryStates.get(tabId)?.succeeded();
            if (dependencies.noticeKindOf(tabId) === 'doesNotAnswer') dependencies.removeNotice(tabId);
        });
        view.webContents.on('did-fail-load', (_event: unknown, errorCode: number, _description: string, validatedUrl: string, isMainFrame: boolean) => {
            if (!isMainFrame || decideLoadFailure(errorCode) === 'ignore') return;
            // A redeem is a POST that sign-in owns, so its failure is never retried here.
            if (new URL(validatedUrl, installation.url).pathname === '/desktop/session') return;
            this.scheduleRetry(tabId, view, validatedUrl, current(), isPreview);
        });
        view.webContents.once('destroyed', () => this.clear(tabId));
    }

    /** Shows "does not answer" over the tab and loads the wanted page again after the next delay; a preview names its host. */
    private scheduleRetry(tabId: number, view: WatchedView, wantedUrl: string, installation: { name: string }, isPreview: boolean): void {
        const state = this.retryStates.get(tabId) ?? this.dependencies.createRetryState?.() ?? new RetryState();
        this.retryStates.set(tabId, state);
        const seconds = state.failed(() => {
            if (!view.webContents.isDestroyed()) void view.webContents.loadURL(wantedUrl).catch(() => undefined);
        });
        const extraQuery: Record<string, string> = { seconds: String(seconds) };
        if (isPreview) extraQuery.name = new URL(wantedUrl).host;
        this.dependencies.showNotice(tabId, 'doesNotAnswer', installation, extraQuery);
    }
}
