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
        const installationSet = new InstallationSet();
        const tabs = new TabManager({ onTabAdded: () => undefined, onTabRemoved: () => undefined, onActiveChanged: () => undefined, onStateChanged: () => undefined });
        const persistence: { current: PersistedWindow } = { current: emptyPersistedWindow };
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
            notices: { show: () => undefined, remove: () => undefined, entries: () => [] },
            resumeTab: () => undefined,
            resumeSignedOut: () => undefined,
            hasView: () => false,
            createView: () => undefined,
            clearInstallationData: () => Promise.resolve(),
            setEmptyNoticeVisible: () => undefined,
            appUrl: () => 'about:blank',
        });
        return { controller, ensureQuickRunning, quick, installationSet };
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
        const { controller, installationSet } = setup([
            { installations: [installation], defaultInstallation: installation.id },
            { installations: [], defaultInstallation: null },
        ]);
        expect(await controller.load()).toBe('ready');
        await controller.refresh();
        expect(installationSet.all).toEqual([]);
    });
});
