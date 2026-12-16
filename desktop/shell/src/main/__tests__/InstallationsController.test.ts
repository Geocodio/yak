import { describe, expect, it, vi } from 'vitest';
import { InstallationSet } from '../installations/InstallationSet';
import { InstallationsController } from '../installations/InstallationsController';
import { emptyPersistedWindow, type PersistedWindow } from '../persistence';
import type { Installation, InstallationsAnswer } from '../quick/QuickLink';
import { TabManager } from '../TabManager';

const installation: Installation = {
    id: 'installation-a',
    name: 'Acme',
    url: 'https://yak.example.test',
    letter: 'A',
    state: 'ready',
    previewHostSuffix: null,
};

describe('InstallationsController', () => {
    function setup(answers: (InstallationsAnswer | 'unavailable')[]) {
        const calls: string[] = [];
        const installationSet = new InstallationSet();
        const tabs = new TabManager({ onTabAdded: () => undefined, onTabRemoved: () => undefined, onActiveChanged: () => undefined, onStateChanged: () => undefined });
        const persistence: { current: PersistedWindow } = { current: emptyPersistedWindow };
        const showNotice = vi.fn();
        const clearInstallationData = vi.fn((_id: string) => Promise.resolve());
        const ensureQuickRunning = vi.fn(() => Promise.resolve<'running' | 'unavailable'>('running'));
        const quick = {
            installations: vi.fn(() => {
                const next = answers.shift() ?? 'unavailable';
                return Promise.resolve<InstallationsAnswer>(next === 'unavailable' ? { error: 'quickUnavailable' } : next);
            }),
        };
        const controller = new InstallationsController({
            quick,
            ensureQuickRunning,
            installationSet,
            tabs,
            persistence,
            savePersistedWindow: () => undefined,
            notices: { show: showNotice, remove: () => undefined, entries: () => [] },
            resumeTab: () => undefined,
            resumeSignedOut: () => undefined,
            hasView: () => false,
            createView: () => undefined,
            clearInstallationData,
            showWindow: (options) => calls.push(options.steal ? 'show-steal' : 'show'),
            hideWindow: () => calls.push('hide'),
            openConnect: () => calls.push('connect'),
            appUrl: () => 'about:blank',
        });
        return { controller, ensureQuickRunning, quick, installationSet, calls, tabs, persistence, clearInstallationData, showNotice };
    }

    it('anInstallationsChangeAfterAnUnavailableLoadStartsYakQuickAgain', async () => {
        const { controller, ensureQuickRunning, installationSet } = setup(['unavailable', { installations: [installation], defaultInstallation: installation.id }]);
        expect(await controller.load()).toBe('unavailable');
        await controller.refresh();
        await vi.waitFor(() => expect(installationSet.all.map((each) => each.id)).toEqual([installation.id]));
        expect(ensureQuickRunning).toHaveBeenCalledTimes(2);
    });

    it('aChangeBeforeAnyLoadDoesNothing', async () => {
        const { controller, quick } = setup([]);
        await controller.refresh();
        expect(quick.installations).not.toHaveBeenCalled();
    });

    it('aChangeAfterASuccessfulLoadAppliesTheNewList', async () => {
        const second = { ...installation, id: 'installation-b' };
        const { controller, installationSet } = setup([
            { installations: [installation], defaultInstallation: installation.id },
            { installations: [second], defaultInstallation: second.id },
        ]);
        expect(await controller.load()).toBe('ready');
        await controller.refresh();
        expect(installationSet.all.map((each) => each.id)).toEqual([second.id]);
    });

    it('aListFromAnUnreadableStoreLeavesTabsAndDataAlone', async () => {
        const { controller, installationSet, tabs, clearInstallationData } = setup([
            { installations: [installation], defaultInstallation: installation.id },
            { installations: [], defaultInstallation: null, isStoreReadable: false },
        ]);
        await controller.load();
        const tabCount = tabs.state.tabs.length;
        expect(tabCount).toBeGreaterThan(0);
        await controller.refresh();
        expect(installationSet.all.map((each) => each.id)).toEqual([installation.id]);
        expect(tabs.state.tabs).toHaveLength(tabCount);
        expect(clearInstallationData).not.toHaveBeenCalled();
    });

    it('aFirstListMissingASavedInstallationClosesItsTabsAndClearsItsData', async () => {
        const { controller, persistence, tabs, clearInstallationData } = setup([{ installations: [installation], defaultInstallation: installation.id }]);
        persistence.current = { activeInstallation: null, installations: { 'saved-only': { urls: ['https://old.example.test/'], activeIndex: 0 } } };
        tabs.open('https://old.example.test/', true, { installationId: 'saved-only' });
        await controller.load();
        expect(tabs.state.tabs.some((tab) => tab.installationId === 'saved-only')).toBe(false);
        expect(clearInstallationData).toHaveBeenCalledExactlyOnceWith('saved-only');
    });

    it('anInstallationUnpairedWhileTheShellWasClosedHasItsDataClearedOnTheFirstList', async () => {
        const { controller, persistence, clearInstallationData } = setup([{ installations: [installation], defaultInstallation: installation.id }]);
        persistence.current = { activeInstallation: null, installations: { 'unpaired-while-closed': { urls: ['https://old.example.test/'], activeIndex: 0 } } };
        await controller.load();
        expect(clearInstallationData).toHaveBeenCalledExactlyOnceWith('unpaired-while-closed');
        expect(Object.keys(persistence.current.installations)).not.toContain('unpaired-while-closed');
    });

    it('anInstallationRemovedFromANonEmptyListLosesItsTabsAndData', async () => {
        const second = { ...installation, id: 'installation-b' };
        const { controller, tabs, clearInstallationData } = setup([
            { installations: [installation, second], defaultInstallation: installation.id },
            { installations: [installation], defaultInstallation: installation.id },
        ]);
        await controller.load();
        tabs.open('https://yak.example.test/', true, { installationId: second.id });
        await controller.refresh();
        expect(tabs.state.tabs.some((tab) => tab.installationId === second.id)).toBe(false);
        expect(clearInstallationData).toHaveBeenCalledExactlyOnceWith(second.id);
    });

    it('anUnreadableStoreOnTheFirstListShowsItsOwnNoticeInsteadOfDidNotStart', async () => {
        const { controller, tabs, showNotice } = setup([{ installations: [], defaultInstallation: null, isStoreReadable: false }]);
        const tab = tabs.open('https://yak.example.test/', true, { installationId: null });
        await controller.startTab(tab);
        expect(showNotice).toHaveBeenCalledWith(tab.id, 'quickStoreUnreadable', null);
        expect(showNotice).not.toHaveBeenCalledWith(expect.anything(), 'quickDidNotStart', expect.anything());
    });

    it('theWindowStaysHiddenWhileTheFirstAnswerIsPending', () => {
        const { controller, calls } = setup([]);
        expect(controller.state).toBe('pending');
        expect(calls).toEqual([]);
    });

    it('anEmptyListHidesTheWindowAndOpensConnect', async () => {
        const { controller, calls } = setup([{ installations: [], defaultInstallation: null }]);
        await controller.load();
        expect(calls).toEqual(['hide', 'connect']);
    });

    it('aFirstListWithAnInstallationShowsTheWindowWithoutStealingFocus', async () => {
        const { controller, calls } = setup([{ installations: [installation], defaultInstallation: installation.id }]);
        await controller.load();
        expect(calls).toEqual(['show']);
    });

    it('signingInFromTheConnectWindowShowsAndFocusesTheWindow', async () => {
        const { controller, calls } = setup([
            { installations: [], defaultInstallation: null },
            { installations: [installation], defaultInstallation: installation.id },
        ]);
        await controller.load();
        await controller.refresh();
        expect(calls).toEqual(['hide', 'connect', 'show-steal']);
    });

    it('aLaterChangeDoesNotShowAWindowThePersonClosed', async () => {
        const second = { ...installation, id: 'installation-b' };
        const { controller, calls } = setup([
            { installations: [installation], defaultInstallation: installation.id },
            { installations: [installation, second], defaultInstallation: installation.id },
        ]);
        await controller.load();
        await controller.refresh();
        expect(calls).toEqual(['show']);
    });

    it('removingTheLastInstallationHidesTheWindowAndOpensConnect', async () => {
        const { controller, calls } = setup([
            { installations: [installation], defaultInstallation: installation.id },
            { installations: [], defaultInstallation: null },
        ]);
        await controller.load();
        await controller.refresh();
        expect(calls).toEqual(['show', 'hide', 'connect']);
    });

    it('anUnavailableYakQuickShowsTheWindowForTheErrorNotice', async () => {
        const { controller, calls } = setup(['unavailable']);
        expect(await controller.load()).toBe('unavailable');
        expect(calls).toEqual(['show']);
    });

    it('aRepeatedEmptyAnswerOpensConnectOnlyOnce', async () => {
        const { controller, calls } = setup([
            { installations: [], defaultInstallation: null },
            { installations: [], defaultInstallation: null },
        ]);
        await controller.load();
        await controller.refresh();
        expect(calls.filter((call) => call === 'connect')).toHaveLength(1);
    });
});
