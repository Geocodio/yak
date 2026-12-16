import { EventEmitter } from 'node:events';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { prepareUpdateInstall, shouldCheckForUpdates, startAutoUpdates, type UpdaterLike } from '../updater';

class FakeUpdater extends EventEmitter {
    autoDownload = false;
    autoInstallOnAppQuit = false;
    feedUrl: unknown = null;
    checkForUpdates = vi.fn(() => Promise.resolve(null));
    quitAndInstall = vi.fn();
    setFeedURL(options: unknown): void {
        this.feedUrl = options;
    }
}

const FOUR_HOURS = 4 * 60 * 60 * 1000;

describe('startAutoUpdates', () => {
    let fake: FakeUpdater;

    beforeEach(() => {
        vi.useFakeTimers();
        fake = new FakeUpdater();
    });
    afterEach(() => vi.useRealTimers());

    let native: EventEmitter;
    const start = (onUpdateReady: (version: string) => void = () => {}) => {
        native = new EventEmitter();
        return startAutoUpdates('http://127.0.0.1:8765', onUpdateReady, fake as unknown as UpdaterLike, { onStaged: () => {}, native });
    };

    it('checksAtStartAndEveryFourHours', async () => {
        start();
        expect(fake.checkForUpdates).toHaveBeenCalledTimes(1);
        expect(fake.autoDownload).toBe(true);
        expect(fake.autoInstallOnAppQuit).toBe(true);
        expect(fake.feedUrl).toEqual({ provider: 'generic', url: 'http://127.0.0.1:8765' });

        await vi.advanceTimersByTimeAsync(FOUR_HOURS - 1);
        expect(fake.checkForUpdates).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(1);
        expect(fake.checkForUpdates).toHaveBeenCalledTimes(2);
    });

    it('anErrorIsIgnoredAndTheNextCheckStillRuns', async () => {
        fake.checkForUpdates.mockRejectedValueOnce(new Error('offline'));
        start();
        fake.emit('error', new Error('offline'));

        await vi.advanceTimersByTimeAsync(FOUR_HOURS);
        expect(fake.checkForUpdates).toHaveBeenCalledTimes(2);
    });

    it('aDownloadedUpdateIsReportedOnceAndNeverInstallsByItself', async () => {
        const onUpdateReady = vi.fn();
        start(onUpdateReady);

        fake.emit('update-downloaded', { version: '0.0.2' });
        native.emit('update-downloaded');
        await vi.advanceTimersByTimeAsync(FOUR_HOURS);
        fake.emit('update-downloaded', { version: '0.0.2' });

        expect(onUpdateReady).toHaveBeenCalledTimes(1);
        expect(onUpdateReady).toHaveBeenCalledWith('0.0.2');
        expect(fake.quitAndInstall).not.toHaveBeenCalled();
    });

    it('restartToUpdateInstalls', () => {
        const handle = start();
        native.emit('update-downloaded');

        handle.restartToUpdate();

        expect(fake.quitAndInstall).toHaveBeenCalledTimes(1);
    });

    it('restartBeforeStagingDoesNotCallQuitAndInstall', () => {
        const handle = start();
        fake.emit('update-downloaded', { version: '0.0.2' });

        handle.restartToUpdate();
        handle.restartToUpdate();

        expect(fake.quitAndInstall).not.toHaveBeenCalled();
    });

    it('reportsReadyOnlyOnceDownloadedAndStaged', () => {
        const onUpdateReady = vi.fn();
        start(onUpdateReady);

        fake.emit('update-downloaded', { version: '0.0.2' });
        expect(onUpdateReady).not.toHaveBeenCalled();
        native.emit('update-downloaded');
        native.emit('update-downloaded');

        expect(onUpdateReady).toHaveBeenCalledTimes(1);
        expect(onUpdateReady).toHaveBeenCalledWith('0.0.2');
    });

    it('stopEndsTheChecks', async () => {
        const handle = start();
        handle.stop();

        await vi.advanceTimersByTimeAsync(FOUR_HOURS * 2);
        expect(fake.checkForUpdates).toHaveBeenCalledTimes(1);
    });
});

describe('shouldCheckForUpdates', () => {
    const settings = { updateFeedUrl: 'http://127.0.0.1:8765', quickBundleIdentifier: 'x', teamIdentifier: null };

    it('noFeedUrlMeansNoChecks', () => {
        expect(shouldCheckForUpdates({ ...settings, updateFeedUrl: null }, true)).toBe(false);
    });

    it('anUnpackagedAppNeverChecks', () => {
        expect(shouldCheckForUpdates(settings, false)).toBe(false);
    });

    it('aPackagedAppWithAFeedChecks', () => {
        expect(shouldCheckForUpdates(settings, true)).toBe(true);
    });
});

describe('update staging', () => {
    it('reportsStagedOnlyOnTheNativeUpdaterEvent', () => {
        const native = new EventEmitter();
        const onStaged = vi.fn();
        startAutoUpdates('http://127.0.0.1:8765', () => {}, new FakeUpdater() as unknown as UpdaterLike, { onStaged, native });
        new EventEmitter().emit('update-downloaded');
        expect(onStaged).not.toHaveBeenCalled();
        native.emit('update-downloaded');
        expect(onStaged).toHaveBeenCalledTimes(1);
    });
});

describe('prepareUpdateInstall', () => {
    it('waitsForYakQuickToQuit', async () => {
        let hasQuit = false;
        const quit = vi.fn(async () => {
            hasQuit = true;
        });
        await prepareUpdateInstall({ quit });
        expect(hasQuit).toBe(true);
    });
});
