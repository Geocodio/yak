import type { NoticePage } from '../signIn/signInPolicy';

type NoticeAction = (tabId: number, action: string) => void;

/** What a notice view needs from a `WebContentsView`; the shell passes the real one, tests pass a fake. */
export type NoticeView = {
    setVisible(isVisible: boolean): void;
    setBounds(bounds: { x: number; y: number; width: number; height: number }): void;
    webContents: {
        on(event: 'will-navigate', listener: (event: { preventDefault(): void }, url: string) => void): unknown;
        focus(): void;
        close(): void;
        loadFile(file: string, options: { query: Record<string, string> }): Promise<unknown>;
    };
};

export type NoticeDependencies = {
    createView(): NoticeView;
    noticePage: string;
    addToWindow(view: NoticeView): void;
    removeFromWindow(view: NoticeView): void;
    layout(): void;
    hasTab(tabId: number): boolean;
    installationIdOfTab(tabId: number): string | null;
    activeTabId(): number | null;
    /** True while the tab's page is in HTML fullscreen: its notice stays out of sight until that ends. */
    isHeldHidden(tabId: number): boolean;
    /** Gives the keyboard back to the tab's page once its notice is gone. */
    focusTab(tabId: number): void;
    /** A `yak-notice:` link in a notice page was followed. */
    onAction: NoticeAction;
};

/** The local pages shown over a tab: one at most per tab, with no preload and no Node. */
export class Notices {
    readonly views = new Map<number, NoticeView>();
    private readonly kinds = new Map<number, NoticePage>();

    constructor(private readonly dependencies: NoticeDependencies) {}

    kindOf(tabId: number): NoticePage | undefined {
        return this.kinds.get(tabId);
    }

    entries(): { tabId: number; installationId: string | null; page: NoticePage }[] {
        return [...this.kinds].map(([tabId, page]) => ({
            tabId,
            page,
            installationId: this.dependencies.installationIdOfTab(tabId),
        }));
    }

    remove(tabId: number): void {
        const notice = this.views.get(tabId);
        if (notice === undefined) return;
        this.views.delete(tabId);
        this.kinds.delete(tabId);
        this.dependencies.removeFromWindow(notice);
        notice.webContents.close();
        if (tabId === this.dependencies.activeTabId()) this.dependencies.focusTab(tabId);
    }

    /** A local page over the tab; its buttons are yak-notice: links caught here. */
    show(tabId: number, page: NoticePage, installation: { name: string } | null, extraQuery: Record<string, string> = {}): void {
        const { dependencies } = this;
        if (!dependencies.hasTab(tabId)) return;
        this.remove(tabId);
        const notice = dependencies.createView();
        this.views.set(tabId, notice);
        this.kinds.set(tabId, page);
        dependencies.addToWindow(notice);
        dependencies.layout();
        const isShown = tabId === dependencies.activeTabId() && !dependencies.isHeldHidden(tabId);
        notice.setVisible(isShown);
        if (isShown) notice.webContents.focus();
        notice.webContents.on('will-navigate', (event, url) => {
            if (!url.startsWith('yak-notice:')) return;
            event.preventDefault();
            dependencies.onAction(tabId, url.slice('yak-notice:'.length));
        });
        const name = installation?.name ?? '';
        void notice.webContents.loadFile(dependencies.noticePage, { query: { notice: page, name, ...extraQuery } });
    }
}

export type NoticeActionDependencies = {
    hasTab(tabId: number): boolean;
    kindOf(tabId: number): NoticePage | undefined;
    openConnect(): Promise<void>;
    retryNow(tabId: number): void;
    retryQuick(): void;
    resumeTab(tabId: number): void;
};

/** What a button on a notice page does. */
export function handleNoticeAction(dependencies: NoticeActionDependencies, tabId: number, action: string): void {
    if (!dependencies.hasTab(tabId)) return;
    if (action === 'signIn') {
        // The installations change that follows a sign-in resumes the tabs; resuming here would run before the person signed in.
        void dependencies.openConnect().catch(() => undefined);
        return;
    }
    if (action === 'openQuick') {
        void dependencies.openConnect().catch(() => undefined);
        return;
    }
    if (action !== 'retry') return;
    const page = dependencies.kindOf(tabId);
    if (page === 'doesNotAnswer') {
        dependencies.retryNow(tabId);
        return;
    }
    if (page === 'quickDidNotStart' || page === 'quickStoreUnreadable' || page === 'startingQuick') {
        dependencies.retryQuick();
    } else {
        dependencies.resumeTab(tabId);
    }
}
