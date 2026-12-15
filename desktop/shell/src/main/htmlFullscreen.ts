export type HtmlFullscreenDependencies = {
    activeTabId(): number | null;
    isWindowFullScreen(): boolean;
    isWindowAlive(): boolean;
    setWindowFullScreen(isFullScreen: boolean): void;
    setStripVisible(isVisible: boolean): void;
    /** Shows or hides the notice of a tab, if it has one. */
    setNoticeVisible(tabId: number, isVisible: boolean): void;
    /** Tells the tab's page to leave fullscreen. */
    exitPage(tabId: number): void;
    layout(): void;
};

/** One tab's page in HTML fullscreen: it fills the window while the strip and the tab's notice stay out of the way. */
export class HtmlFullscreen {
    private current: { tabId: number; wasWindowFullScreen: boolean } | null = null;

    constructor(private readonly dependencies: HtmlFullscreenDependencies) {}

    /** The tab in fullscreen, if any. */
    get tabId(): number | null {
        return this.current?.tabId ?? null;
    }

    /** Only the active tab, and only one at a time, may fill the window; any other page is told to leave again. */
    enter(tabId: number): void {
        const { dependencies } = this;
        if (tabId !== dependencies.activeTabId() || this.current !== null) {
            dependencies.exitPage(tabId);
            return;
        }
        this.current = { tabId, wasWindowFullScreen: dependencies.isWindowFullScreen() };
        dependencies.setStripVisible(false);
        dependencies.setNoticeVisible(tabId, false);
        dependencies.setWindowFullScreen(true);
        dependencies.layout();
    }

    /** Puts the strip, the notice, the layout and the window's earlier full-screen state back. */
    leave(): void {
        const { dependencies } = this;
        const state = this.current;
        if (state === null) return;
        // Cleared first: the window's own leave-full-screen event that setWindowFullScreen causes finds nothing to leave.
        this.current = null;
        dependencies.setStripVisible(true);
        dependencies.setNoticeVisible(state.tabId, state.tabId === dependencies.activeTabId());
        if (!dependencies.isWindowAlive()) return;
        dependencies.setWindowFullScreen(state.wasWindowFullScreen);
        dependencies.layout();
    }

    /** The page left fullscreen by itself (Escape, its own button). */
    pageLeft(tabId: number): void {
        if (this.current?.tabId === tabId) this.leave();
    }

    /** The tab's page crashed, was destroyed, was closed or loaded another document. */
    pageGone(tabId: number): void {
        this.pageLeft(tabId);
    }

    /** The person left the window's full screen (green button, shortcut, menu): the page leaves too. */
    windowLeftFullScreen(): void {
        this.endForWindow();
    }

    /** The window is about to hide. */
    beforeHide(): void {
        this.endForWindow();
    }

    /** Another tab became active. */
    activeChanged(tabId: number | null): void {
        if (this.current !== null && this.current.tabId !== tabId) this.endForWindow();
    }

    private endForWindow(): void {
        if (this.current === null) return;
        this.dependencies.exitPage(this.current.tabId);
        this.leave();
    }
}
