import { describe, expect, it } from 'vitest';
import { goneInstallations, InstallationSet } from '../installations/InstallationSet';
import { installationPartition } from '../links/linkRules';
import { dropUnknownInstallations, emptyPersistedWindow, withInstallationTabs } from '../persistence';
import { TabManager } from '../TabManager';
import type { Installation, InstallationsAnswer } from '../quick/QuickLink';

const make = (id: string): Installation => ({ id, name: id, url: `https://${id}.example.test`, letter: 'Y', state: 'ready', previewHostSuffix: null });
const answer = (ids: string[], defaultInstallation: string | null = null): InstallationsAnswer => ({ installations: ids.map(make), defaultInstallation });

describe('InstallationSet', () => {
    it('picks the default first, then the first listed', () => {
        const set = new InstallationSet();
        expect(set.apply(answer(['a', 'b'], 'b')).added).toEqual(['a', 'b']);
        expect(set.active).toBe('b');
    });

    it('aRemovedInstallationIsReported', () => {
        const set = new InstallationSet();
        set.apply(answer(['a', 'b']));
        expect(set.apply(answer(['b']))).toEqual({ added: [], removed: ['a'] });
    });

    it('theActiveInstallationFallsBackToTheDefaultWhenRemoved', () => {
        const set = new InstallationSet();
        set.apply(answer(['a', 'b', 'c'], 'c'));
        set.switchTo('a');
        set.apply(answer(['b', 'c'], 'c'));
        expect(set.active).toBe('c');
    });

    it('noInstallationsLeavesNoActive', () => {
        const set = new InstallationSet();
        set.apply(answer(['a']));
        set.apply(answer([]));
        expect(set.active).toBeNull();
    });

    it('keeps everything when Yak Quick answers with an error', () => {
        const set = new InstallationSet();
        set.apply(answer(['a']));
        expect(set.apply({ error: 'quickUnavailable' })).toEqual({ added: [], removed: [] });
        expect(set.all).toHaveLength(1);
    });

    it('does not switch to an unknown installation', () => {
        const set = new InstallationSet();
        set.apply(answer(['a']));
        expect(set.switchTo('zzz')).toBe(false);
        expect(set.active).toBe('a');
    });

    it('finds an installation by origin', () => {
        const set = new InstallationSet();
        set.apply(answer(['a']));
        expect(set.forOrigin('https://a.example.test/threads')?.id).toBe('a');
        expect(set.forOrigin('https://evil.test/')).toBeNull();
    });
});

describe('removing an installation with open tabs', () => {
    it('closes its tabs, clears its data and drops its saved tabs', () => {
        const set = new InstallationSet();
        set.apply(answer(['a', 'b']));
        const { removed } = set.apply(answer(['b']));
        const tabs = new TabManager({ onTabAdded: () => {}, onTabRemoved: () => {}, onActiveChanged: () => {}, onStateChanged: () => {} });
        tabs.open('https://a.example.test/1', true, { installationId: 'a' });
        tabs.open('https://a.example.test/2', true, { installationId: 'a', preview: true });
        tabs.open('https://b.example.test/1', true, { installationId: 'b' });
        const saved = withInstallationTabs(withInstallationTabs(emptyPersistedWindow, 'a', { urls: ['x'], activeIndex: 0 }), 'b', { urls: ['y'], activeIndex: 0 });

        const gone = goneInstallations(removed, ['b'], [...tabs.state.tabs.map((tab) => tab.installationId), ...Object.keys(saved.installations)]);
        tabs.closeWhere((tab) => gone.includes(tab.installationId ?? ''));

        expect(gone).toEqual(['a']);
        expect(gone.map(installationPartition)).toEqual(['persist:installation-a']);
        expect(tabs.state.tabs.map((tab) => tab.installationId)).toEqual(['b']);
        expect(Object.keys(dropUnknownInstallations(saved, ['b']).installations)).toEqual(['b']);
    });

    it('finds an id still in use that is no longer listed', () => {
        expect(goneInstallations([], ['b'], ['b', 'c', null])).toEqual(['c']);
    });
});
