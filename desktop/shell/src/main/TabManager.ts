export type TabRecord = { id: number; url: string; title: string; installationId: string | null; preview: boolean };
export type TabMeta = { installationId?: string | null; preview?: boolean };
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

    /** Undefined shows every tab; otherwise only the tabs of that installation take part in shortcuts and closing rules. */
    private scopeId: string | null | undefined = undefined;

    private readonly lastActiveByInstallation = new Map<string | null, number>();

    public constructor(private readonly delegate: TabDelegate) {}

    public get state(): TabsState {
        return { tabs: this.tabs.map((tab) => ({ ...tab })), activeId: this.activeId };
    }

    /**
     * Append a tab. Foregrounds it by default; pass `activate = false` for a
     * ⌘-click / background-tab open, which adds the tab behind the current one
     * so the caller keeps working the tab they're on.
     */
    public open(url: string, activate = true, meta: TabMeta = {}): TabRecord {
        const tab: TabRecord = { id: this.nextId++, url, title: url, installationId: meta.installationId ?? null, preview: meta.preview ?? false };
        this.tabs.push(tab);
        this.delegate.onTabAdded({ ...tab });
        if (activate || this.activeId === null) {
            this.setActive(tab.id);
        }
        this.delegate.onStateChanged(this.state);
        return { ...tab };
    }

    public close(id: number): void {
        // Never close the last visible tab -- at least one must always stay visible.
        if (this.scoped.length <= 1) return;
        this.remove(id);
    }

    /** Removes every tab the predicate matches, with no last tab rule: an installation that is gone keeps no tab. */
    public closeWhere(matches: (tab: TabRecord) => boolean): void {
        for (const tab of this.tabs.filter(matches)) this.remove(tab.id);
    }

    public setScope(installationId: string | null | undefined): void {
        this.scopeId = installationId;
        this.delegate.onStateChanged(this.state);
    }

    /** The tabs the strip shows, in order. */
    public get scoped(): TabRecord[] {
        return this.tabs.filter((tab) => this.inScope(tab));
    }

    public lastActiveFor(installationId: string | null): number | undefined {
        const id = this.lastActiveByInstallation.get(installationId);
        return this.tabs.some((tab) => tab.id === id) ? id : undefined;
    }

    private inScope(tab: TabRecord): boolean {
        return this.scopeId === undefined || tab.installationId === this.scopeId;
    }

    private remove(id: number): void {
        const index = this.tabs.findIndex((tab) => tab.id === id);
        if (index === -1) return;

        const scopedBefore = this.scoped;
        this.tabs.splice(index, 1);
        this.delegate.onTabRemoved(id);

        if (this.activeId === id) {
            const scopedIndex = scopedBefore.findIndex((tab) => tab.id === id);
            const remaining = this.scoped;
            const neighbor = remaining[scopedIndex] ?? remaining[scopedIndex - 1] ?? this.tabs[index] ?? this.tabs[index - 1] ?? null;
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
        const tab = this.scoped[index];
        if (tab !== undefined) this.activate(tab.id);
    }

    /** ⌘9: always the last tab, however many there are. */
    public activateLast(): void {
        this.activateAt(this.scoped.length - 1);
    }

    /** ⌃Tab / ⌃⇧Tab with wrap-around. */
    public cycle(delta: 1 | -1): void {
        const visible = this.scoped;
        if (visible.length < 2 || this.activeId === null) return;
        const index = visible.findIndex((tab) => tab.id === this.activeId);
        if (index === -1) return;
        const next = (index + delta + visible.length) % visible.length;
        this.activate(visible[next].id);
    }

    /** Indexes count the visible tabs. */
    public reorder(from: number, to: number): void {
        const visible = this.scoped;
        const tab = visible[from];
        const target = visible[to];
        if (tab === undefined || target === undefined) return;
        this.tabs.splice(this.tabs.indexOf(tab), 1);
        this.tabs.splice(this.tabs.indexOf(target) + (to > from ? 1 : 0), 0, tab);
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
        // A tab that never had a page is titled with its address, so the two stay the same.
        if (tab.title === tab.url) tab.title = url;
        tab.url = url;
        this.delegate.onStateChanged(this.state);
    }

    /** The tabs of one installation (all tabs when the predicate is omitted); preview tabs are not worth saving. */
    public serialize(installationId?: string): PersistedTabs {
        const own = this.tabs.filter((tab) => !tab.preview && (installationId === undefined || tab.installationId === installationId));
        const active = own.findIndex((tab) => tab.id === this.activeId);
        const remembered = own.findIndex((tab) => tab.id === this.lastActiveFor(installationId ?? null));
        return { urls: own.map((tab) => tab.url), activeIndex: Math.max(0, active !== -1 ? active : remembered) };
    }

    /** Opens the saved tabs for an installation behind the current tab and picks the saved active one. */
    public restore(data: PersistedTabs, meta: TabMeta = {}): void {
        const wasEmpty = this.activeId === null;
        const opened = data.urls.map((url) => this.open(url, false, meta));
        const active = opened[data.activeIndex] ?? opened[0];
        if (active !== undefined) this.lastActiveByInstallation.set(meta.installationId ?? null, active.id);
        if (active !== undefined && wasEmpty) this.activate(active.id);
    }

    private setActive(id: number | null): void {
        this.activeId = id;
        const tab = this.tabs.find((candidate) => candidate.id === id);
        if (tab !== undefined) this.lastActiveByInstallation.set(tab.installationId, tab.id);
        this.delegate.onActiveChanged(id);
    }
}

/** ⌘W closes the tab, and the last tab of the window closes the window. */
export function decideCloseTab(shownTabCount: number): 'closeTab' | 'closeWindow' {
    return shownTabCount <= 1 ? 'closeWindow' : 'closeTab';
}
