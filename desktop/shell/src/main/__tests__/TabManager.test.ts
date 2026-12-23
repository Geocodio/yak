import { beforeEach, describe, expect, it } from 'vitest';
import { decideCloseTab, TabManager, type TabDelegate, type TabsState } from '../TabManager';

type Call = { event: string; payload: unknown };

function makeDelegate() {
    const calls: Call[] = [];
    const delegate: TabDelegate = {
        onTabAdded: (tab) => calls.push({ event: 'added', payload: tab }),
        onTabRemoved: (id) => calls.push({ event: 'removed', payload: id }),
        onActiveChanged: (id) => calls.push({ event: 'active', payload: id }),
        onStateChanged: (state) => calls.push({ event: 'state', payload: state }),
    };
    return { calls, delegate };
}

const HOME = 'https://app.example.com/';

describe('TabManager', () => {
    let calls: Call[];
    let tabs: TabManager;

    beforeEach(() => {
        const made = makeDelegate();
        calls = made.calls;
        tabs = new TabManager(made.delegate);
    });

    it('opens a tab, activates it, and assigns increasing ids', () => {
        const first = tabs.open(HOME);
        const second = tabs.open(`${HOME}tickets/a`);

        expect(second.id).toBeGreaterThan(first.id);
        expect(tabs.state.activeId).toBe(second.id);
        expect(tabs.state.tabs.map((t) => t.url)).toEqual([HOME, `${HOME}tickets/a`]);
    });

    it('opens a background tab without stealing focus from the current one', () => {
        const a = tabs.open(HOME);
        const b = tabs.open(`${HOME}tickets/a`, false);

        // The new tab exists and is appended, but the active tab is untouched.
        expect(tabs.state.tabs.map((t) => t.id)).toEqual([a.id, b.id]);
        expect(tabs.state.activeId).toBe(a.id);
    });

    it('activates the very first tab even when opened in the background', () => {
        // A background open with no current tab would otherwise leave nothing
        // visible -- there must always be an active tab once one exists.
        const a = tabs.open(HOME, false);

        expect(tabs.state.activeId).toBe(a.id);
    });

    it('fires added and state (but not active) on a background open', () => {
        tabs.open(HOME);
        calls.length = 0;

        tabs.open(`${HOME}tickets/a`, false);

        expect(calls.map((c) => c.event)).toEqual(['added', 'state']);
    });

    it('fires added, active, and state on open -- in that order', () => {
        tabs.open(HOME);

        expect(calls.map((c) => c.event)).toEqual(['added', 'active', 'state']);
    });

    it('activates the right neighbor when the active tab closes', () => {
        const a = tabs.open(`${HOME}a`);
        const b = tabs.open(`${HOME}b`);
        const c = tabs.open(`${HOME}c`);
        tabs.activate(b.id);

        tabs.close(b.id);

        expect(tabs.state.activeId).toBe(c.id);
        expect(tabs.state.tabs.map((t) => t.id)).toEqual([a.id, c.id]);
    });

    it('activates the left neighbor when the rightmost active tab closes', () => {
        const a = tabs.open(`${HOME}a`);
        const b = tabs.open(`${HOME}b`);

        tabs.close(b.id);

        expect(tabs.state.activeId).toBe(a.id);
    });

    it('keeps the active tab when a background tab closes', () => {
        const a = tabs.open(`${HOME}a`);
        const b = tabs.open(`${HOME}b`);
        tabs.activate(a.id);

        tabs.close(b.id);

        expect(tabs.state.activeId).toBe(a.id);
    });

    it('refuses to close the last remaining tab', () => {
        const a = tabs.open(HOME);
        calls.length = 0;

        tabs.close(a.id);

        expect(tabs.state.tabs.map((t) => t.id)).toEqual([a.id]);
        expect(tabs.state.activeId).toBe(a.id);
        expect(calls).toEqual([]);
    });

    it('allows closing down to a single tab, but no further', () => {
        const a = tabs.open(`${HOME}a`);
        const b = tabs.open(`${HOME}b`);

        tabs.close(b.id);
        expect(tabs.state.tabs.map((t) => t.id)).toEqual([a.id]);

        tabs.close(a.id);
        expect(tabs.state.tabs.map((t) => t.id)).toEqual([a.id]);
        expect(tabs.state.activeId).toBe(a.id);
    });

    it('jumps by index, with the last slot pinned to the last tab', () => {
        tabs.open(`${HOME}a`);
        const b = tabs.open(`${HOME}b`);
        const c = tabs.open(`${HOME}c`);

        tabs.activateAt(1);
        expect(tabs.state.activeId).toBe(b.id);

        tabs.activateLast();
        expect(tabs.state.activeId).toBe(c.id);
    });

    it('ignores out-of-range index jumps', () => {
        const a = tabs.open(`${HOME}a`);

        tabs.activateAt(5);

        expect(tabs.state.activeId).toBe(a.id);
    });

    it('cycles forward and backward with wrap-around', () => {
        const a = tabs.open(`${HOME}a`);
        tabs.open(`${HOME}b`);
        const c = tabs.open(`${HOME}c`);

        tabs.cycle(1);
        expect(tabs.state.activeId).toBe(a.id);

        tabs.cycle(-1);
        expect(tabs.state.activeId).toBe(c.id);
    });

    it('reorders tabs without changing which one is active', () => {
        const a = tabs.open(`${HOME}a`);
        const b = tabs.open(`${HOME}b`);
        const c = tabs.open(`${HOME}c`);
        tabs.activate(a.id);

        tabs.reorder(0, 2);

        expect(tabs.state.tabs.map((t) => t.id)).toEqual([b.id, c.id, a.id]);
        expect(tabs.state.activeId).toBe(a.id);
    });

    it('updates a title and notifies state only', () => {
        const a = tabs.open(HOME);
        calls.length = 0;

        tabs.setTitle(a.id, 'Queue -- Yak');

        expect(tabs.state.tabs[0].title).toBe('Queue -- Yak');
        expect(calls.map((c) => c.event)).toEqual(['state']);
    });

    it('tracks the url a tab navigates to', () => {
        const a = tabs.open(HOME);

        tabs.setUrl(a.id, `${HOME}tickets/b`);

        expect(tabs.state.tabs[0].url).toBe(`${HOME}tickets/b`);
    });

    it('round-trips through serialize/restore, preserving the active index', () => {
        tabs.open(`${HOME}a`);
        const b = tabs.open(`${HOME}b`);
        tabs.open(`${HOME}c`);
        tabs.activate(b.id);

        const persisted = tabs.serialize();
        expect(persisted).toEqual({ urls: [`${HOME}a`, `${HOME}b`, `${HOME}c`], activeIndex: 1 });

        const fresh = makeDelegate();
        const restored = new TabManager(fresh.delegate);
        restored.restore(persisted);

        const state = restored.state as TabsState;
        expect(state.tabs.map((t) => t.url)).toEqual([`${HOME}a`, `${HOME}b`, `${HOME}c`]);
        expect(state.activeId).toBe(state.tabs[1].id);
    });

    it('keeps the address as the title of a tab that has no page yet, and leaves a real title alone', () => {
        const tab = tabs.open(`${HOME}a`);
        tabs.setUrl(tab.id, `${HOME}a#card`);
        expect(tabs.state.tabs[0]).toMatchObject({ url: `${HOME}a#card`, title: `${HOME}a#card` });

        tabs.setTitle(tab.id, 'Add team invites');
        tabs.setUrl(tab.id, `${HOME}b`);
        expect(tabs.state.tabs[0]).toMatchObject({ url: `${HOME}b`, title: 'Add team invites' });
    });

    it('restores an empty snapshot as a no-op', () => {
        const fresh = makeDelegate();
        const restored = new TabManager(fresh.delegate);

        restored.restore({ urls: [], activeIndex: 0 });

        expect(restored.state.tabs).toEqual([]);
    });
});

describe('TabManager scope', () => {
    it('limits shortcuts, cycling and the last tab rule to the scoped installation', () => {
        const { delegate } = (() => {
            const events: string[] = [];
            return { delegate: { onTabAdded: () => {}, onTabRemoved: (id: number) => events.push(`removed ${id}`), onActiveChanged: () => {}, onStateChanged: () => {} } };
        })();
        const tabs = new TabManager(delegate);
        const a1 = tabs.open('https://a.example.test/1', true, { installationId: 'a' });
        const b1 = tabs.open('https://b.example.test/1', true, { installationId: 'b' });
        const a2 = tabs.open('https://a.example.test/2', true, { installationId: 'a' });
        tabs.setScope('a');

        tabs.activateAt(1);
        expect(tabs.state.activeId).toBe(a2.id);
        tabs.cycle(1);
        expect(tabs.state.activeId).toBe(a1.id);
        tabs.setScope('b');
        tabs.close(b1.id);
        expect(tabs.state.tabs.map((tab) => tab.id)).toContain(b1.id);
    });

    it('closeWhere removes every tab of an installation, even the last', () => {
        const tabs = new TabManager({ onTabAdded: () => {}, onTabRemoved: () => {}, onActiveChanged: () => {}, onStateChanged: () => {} });
        tabs.open('https://a.example.test/1', true, { installationId: 'a' });
        tabs.open('https://b.example.test/1', true, { installationId: 'b' });
        tabs.closeWhere((tab) => tab.installationId === 'a');
        tabs.closeWhere((tab) => tab.installationId === 'b');
        expect(tabs.state).toEqual({ tabs: [], activeId: null });
    });

    it('serializes one installation without its preview tabs', () => {
        const tabs = new TabManager({ onTabAdded: () => {}, onTabRemoved: () => {}, onActiveChanged: () => {}, onStateChanged: () => {} });
        tabs.open('https://a.example.test/1', true, { installationId: 'a' });
        tabs.open('https://p.preview.example.test/', true, { installationId: 'a', preview: true });
        tabs.open('https://a.example.test/2', true, { installationId: 'a' });
        tabs.open('https://b.example.test/1', true, { installationId: 'b' });
        expect(tabs.serialize('a')).toEqual({ urls: ['https://a.example.test/1', 'https://a.example.test/2'], activeIndex: 1 });
    });
});

describe('decideCloseTab', () => {
    it('closes the window with the last tab and the tab otherwise', () => {
        expect(decideCloseTab(1)).toBe('closeWindow');
        expect(decideCloseTab(0)).toBe('closeWindow');
        expect(decideCloseTab(2)).toBe('closeTab');
    });
});
