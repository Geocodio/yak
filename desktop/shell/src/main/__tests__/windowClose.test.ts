import { describe, expect, it, vi } from 'vitest';
import { decideBeforeQuit, decideShowWindow, decideWindowClose, decideWindowVisibility, QuitGuard, restartToUpdate } from '../windowClose';

it('hides the window on macOS unless the app is quitting', () => {
    expect(decideWindowClose(false, 'darwin')).toBe('hide');
    expect(decideWindowClose(true, 'darwin')).toBe('close');
    expect(decideWindowClose(false, 'linux')).toBe('close');
});

it('quitsInsteadOfShowingADestroyedWindow', () => {
    expect(decideShowWindow(false)).toBe('show');
    expect(decideShowWindow(true)).toBe('quit');
});

it('showsTheWindowOnlyWithAReason', () => {
    expect(decideWindowVisibility({ installationsState: 'pending', count: 0 })).toBe('wait');
    expect(decideWindowVisibility({ installationsState: 'unavailable', count: 0 })).toBe('show');
    expect(decideWindowVisibility({ installationsState: 'ready', count: 0 })).toBe('hidden-connect');
    expect(decideWindowVisibility({ installationsState: 'ready', count: 2 })).toBe('show');
});

describe('restart to update', () => {
    it('marksTheAppAsQuittingBeforeTheInstallerClosesTheWindow', async () => {
        const order: string[] = [];
        const guard = new QuitGuard(() => order.push('saved'));
        await restartToUpdate({
            isAllowed: true,
            guard,
            prepareUpdateInstall: async () => {
                order.push('quickQuit');
            },
            // The installer closes the window while it runs; the window must close for real then.
            restart: () => order.push(`closed:${guard.closeDecision('darwin')}`),
        });
        expect(order).toEqual(['saved', 'quickQuit', 'closed:close']);
    });

    it('doesNothingWhenTheSenderOrTheUpdateIsNotReady', async () => {
        const guard = new QuitGuard(() => undefined);
        const restart = vi.fn();
        const prepareUpdateInstall = vi.fn(async () => {});
        await restartToUpdate({ isAllowed: false, guard, prepareUpdateInstall, restart });
        expect(prepareUpdateInstall).not.toHaveBeenCalled();
        expect(restart).not.toHaveBeenCalled();
        expect(guard.closeDecision('darwin')).toBe('hide');
    });
});

describe('restartToUpdate after the preparation', () => {
    it('skipsTheRestartAndLetsTheWindowHideAgainWhenItIsShownMeanwhile', async () => {
        const guard = new QuitGuard(() => {});
        const restart = vi.fn();
        await restartToUpdate({ isAllowed: true, guard, prepareUpdateInstall: async () => {}, restart, isStillAllowed: () => false });
        expect(restart).not.toHaveBeenCalled();
        expect(guard.closeDecision('darwin')).toBe('hide');
    });
});

describe('quit edge cases', () => {
    it('decidesWhetherTheFirstQuitWaitsForTheUpdatePreparation', () => {
        expect(decideBeforeQuit({ isUpdateReady: true, isUpdatePrepared: false })).toBe('prepare-then-quit');
        expect(decideBeforeQuit({ isUpdateReady: true, isUpdatePrepared: true })).toBe('quit');
        expect(decideBeforeQuit({ isUpdateReady: false, isUpdatePrepared: false })).toBe('quit');
    });

    it('keepsAQuitThePersonStartedDuringTheIdleInstallPreparation', async () => {
        const guard = new QuitGuard(() => {});
        await restartToUpdate({
            isAllowed: true,
            guard,
            prepareUpdateInstall: async () => guard.quitStarted(),
            restart: vi.fn(),
            isStillAllowed: () => false,
        });
        expect(guard.closeDecision('darwin')).toBe('close');
    });

    it('callsOffTheQuitWhenThePreparationFails', async () => {
        const guard = new QuitGuard(() => {});
        await expect(
            restartToUpdate({ isAllowed: true, guard, prepareUpdateInstall: async () => Promise.reject(new Error('boom')), restart: vi.fn() }),
        ).rejects.toThrow('boom');
        expect(guard.closeDecision('darwin')).toBe('hide');
    });
});
