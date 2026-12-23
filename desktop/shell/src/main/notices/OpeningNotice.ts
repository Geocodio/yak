import type { NoticePage } from '../signIn/signInPolicy';

/** A page that is quicker than this opens with no notice, so nothing flashes. */
export const OPENING_NOTICE_DELAY_MS = 400;

/** Resolves once Yak has drawn its first page; a page that is not one of Yak's counts as drawn. */
export const PAGE_IS_DRAWN_SCRIPT = `new Promise((resolve) => {
    const app = document.querySelector('#app');
    if (app === null || app.firstElementChild !== null) return resolve(true);
    new MutationObserver((_changes, observer) => {
        if (app.firstElementChild === null) return;
        observer.disconnect();
        resolve(true);
    }).observe(app, { childList: true });
})`;

export type OpeningNoticeDependencies = {
    show(tabId: number, page: NoticePage): void;
    remove(tabId: number): void;
    kindOf(tabId: number): NoticePage | undefined;
    activeTabId(): number | null;
};

/** Says "Opening ..." over the tab in front while its page takes long to appear. A notice that says more is left alone. */
export class OpeningNotice {
    /** The tabs whose page has not appeared; true once it has taken long enough to say so. */
    private readonly waiting = new Map<number, { isLate: boolean; timer?: ReturnType<typeof setTimeout> }>();

    constructor(private readonly dependencies: OpeningNoticeDependencies) {}

    /** The tab starts to load. After a click on a button the notice shows at once, as the answer to the click. */
    start(tabId: number, isAfterClick = false): void {
        clearTimeout(this.waiting.get(tabId)?.timer);
        if (isAfterClick) {
            this.waiting.set(tabId, { isLate: true });
            this.refresh(tabId);
            return;
        }
        const timer = setTimeout(() => {
            this.waiting.set(tabId, { isLate: true });
            this.refresh(tabId);
        }, OPENING_NOTICE_DELAY_MS);
        this.waiting.set(tabId, { isLate: false, timer });
    }

    /** Shows the notice if the tab is in front, still waits and has nothing else to say. */
    refresh(tabId: number): void {
        const { dependencies } = this;
        if (this.waiting.get(tabId)?.isLate !== true || tabId !== dependencies.activeTabId() || dependencies.kindOf(tabId) !== undefined) return;
        dependencies.show(tabId, 'opening');
    }

    /** The page has appeared, or the tab is gone. */
    finish(tabId: number): void {
        clearTimeout(this.waiting.get(tabId)?.timer);
        this.waiting.delete(tabId);
        if (this.dependencies.kindOf(tabId) === 'opening') this.dependencies.remove(tabId);
    }
}
