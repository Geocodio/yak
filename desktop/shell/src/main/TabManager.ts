export type TabRecord = { id: number; url: string; title: string };
export type TabsState = { tabs: TabRecord[]; activeId: number | null };
export type PersistedTabs = { urls: string[]; activeIndex: number };

export interface TabDelegate {
    /** Create the backing webview for a new tab. */
    onTabAdded(tab: TabRecord): void;
    /** Destroy the backing webview. */
    onTabRemoved(id: number): void;
    /** Show the webview for `id`, hide the others; null = no tabs left. */
    onActiveChanged(id: number | null): void;
    /** Any change worth pushing to the tab strip / persisting. */
    onStateChanged(state: TabsState): void;
}

/**
 * Pure tab semantics -- ordering, activation, close-neighbor rules -- with all
 * Electron effects pushed through the delegate. Deliberately imports nothing
 * from electron so the whole policy is unit-testable.
 */
export class TabManager {
    private tabs: TabRecord[] = [];

    private activeId: number | null = null;

    private nextId = 1;

    public constructor(private readonly delegate: TabDelegate) {}

    public get state(): TabsState {
        return { tabs: this.tabs.map((tab) => ({ ...tab })), activeId: this.activeId };
    }

    /**
     * Append a tab. Foregrounds it by default; pass `activate = false` for a
     * ⌘-click / background-tab open, which adds the tab behind the current one
     * so the caller keeps working the tab they're on.
     */
    public open(url: string, activate = true): TabRecord {
        const tab: TabRecord = { id: this.nextId++, url, title: url };
        this.tabs.push(tab);
        this.delegate.onTabAdded({ ...tab });
        if (activate || this.activeId === null) {
            this.setActive(tab.id);
        }
        this.delegate.onStateChanged(this.state);
        return { ...tab };
    }

    public close(id: number): void {
        // Never close the last tab -- at least one must always stay visible.
        if (this.tabs.length <= 1) return;

        const index = this.tabs.findIndex((tab) => tab.id === id);
        if (index === -1) return;

        this.tabs.splice(index, 1);
        this.delegate.onTabRemoved(id);

        if (this.activeId === id) {
            const neighbor = this.tabs[index] ?? this.tabs[index - 1] ?? null;
            this.setActive(neighbor === null ? null : neighbor.id);
        }

        this.delegate.onStateChanged(this.state);
    }

    public activate(id: number): void {
        if (this.activeId === id || !this.tabs.some((tab) => tab.id === id)) return;
        this.setActive(id);
        this.delegate.onStateChanged(this.state);
    }

    /** ⌘1–8: zero-based index; out of range is a no-op. */
    public activateAt(index: number): void {
        const tab = this.tabs[index];
        if (tab !== undefined) this.activate(tab.id);
    }

    /** ⌘9: always the last tab, however many there are. */
    public activateLast(): void {
        this.activateAt(this.tabs.length - 1);
    }

    /** ⌃Tab / ⌃⇧Tab with wrap-around. */
    public cycle(delta: 1 | -1): void {
        if (this.tabs.length < 2 || this.activeId === null) return;
        const index = this.tabs.findIndex((tab) => tab.id === this.activeId);
        const next = (index + delta + this.tabs.length) % this.tabs.length;
        this.activate(this.tabs[next].id);
    }

    public reorder(from: number, to: number): void {
        const tab = this.tabs[from];
        if (tab === undefined || this.tabs[to] === undefined) return;
        this.tabs.splice(from, 1);
        this.tabs.splice(to, 0, tab);
        this.delegate.onStateChanged(this.state);
    }

    public setTitle(id: number, title: string): void {
        const tab = this.tabs.find((candidate) => candidate.id === id);
        if (tab === undefined || tab.title === title) return;
        tab.title = title;
        this.delegate.onStateChanged(this.state);
    }

    /** Track in-tab navigation so persistence saves where the tab really is. */
    public setUrl(id: number, url: string): void {
        const tab = this.tabs.find((candidate) => candidate.id === id);
        if (tab === undefined || tab.url === url) return;
        tab.url = url;
        this.delegate.onStateChanged(this.state);
    }

    public serialize(): PersistedTabs {
        return {
            urls: this.tabs.map((tab) => tab.url),
            activeIndex: Math.max(0, this.tabs.findIndex((tab) => tab.id === this.activeId)),
        };
    }

    public restore(data: PersistedTabs): void {
        for (const url of data.urls) this.open(url);
        this.activateAt(data.activeIndex);
    }

    private setActive(id: number | null): void {
        this.activeId = id;
        this.delegate.onActiveChanged(id);
    }
}
