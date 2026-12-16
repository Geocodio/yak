import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { decideBeforeQuit, isUpdateInstallable, decideShowWindow, decideWindowClose, decideWindowVisibility, QuitGuard, recoverFromInstall, ShutdownFlag, restartToUpdate, startInstall } from '../windowClose';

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
    it('installsOnQuitOnlyWhenSquirrelStagedTheUpdate', () => {
        expect(decideBeforeQuit({ isUpdateStaged: true, isUpdatePrepared: false, isSystemShuttingDown: false })).toBe('prepare-then-install');
        expect(decideBeforeQuit({ isUpdateStaged: true, isUpdatePrepared: true, isSystemShuttingDown: false })).toBe('quit');
        expect(decideBeforeQuit({ isUpdateStaged: false, isUpdatePrepared: false, isSystemShuttingDown: false })).toBe('quit');
        expect(decideBeforeQuit({ isUpdateStaged: true, isUpdatePrepared: false, isSystemShuttingDown: true })).toBe('quit');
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

describe('a failed or called-off install', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    it('recoversWhenTheInstallIsCalledOff', async () => {
        const recover = vi.fn();
        await restartToUpdate({ isAllowed: true, guard: new QuitGuard(() => {}), prepareUpdateInstall: async () => {}, restart: vi.fn(), isStillAllowed: () => false, recover });
        expect(recover).toHaveBeenCalledTimes(1);
    });

    it('recoversWhenThePreparationFails', async () => {
        const recover = vi.fn();
        await expect(
            restartToUpdate({ isAllowed: true, guard: new QuitGuard(() => {}), prepareUpdateInstall: async () => Promise.reject(new Error('boom')), restart: vi.fn(), recover }),
        ).rejects.toThrow('boom');
        expect(recover).toHaveBeenCalledTimes(1);
    });

    it('recoversWhenTheAppHasNotQuitAfterAMinute', async () => {
        const recover = vi.fn();
        const guard = new QuitGuard(() => {});
        await restartToUpdate({ isAllowed: true, guard, prepareUpdateInstall: async () => {}, restart: vi.fn(), recover });
        vi.advanceTimersByTime(59_999);
        expect(recover).not.toHaveBeenCalled();
        vi.advanceTimersByTime(1);
        expect(recover).toHaveBeenCalledTimes(1);
        expect(guard.closeDecision('darwin')).toBe('hide');
    });

    it('keepsAQuitThePersonStartedWhenRecovering', async () => {
        const guard = new QuitGuard(() => {});
        await restartToUpdate({ isAllowed: true, guard, prepareUpdateInstall: async () => guard.quitStarted(), restart: vi.fn(), recover: vi.fn() });
        vi.advanceTimersByTime(60_000);
        expect(guard.closeDecision('darwin')).toBe('close');
    });

    it('recoversWhenTheRestartThrows', () => {
        const recover = vi.fn();
        expect(() => startInstall(() => { throw new Error('no'); }, recover)).toThrow('no');
        expect(recover).toHaveBeenCalledTimes(1);
        vi.advanceTimersByTime(60_000);
        expect(recover).toHaveBeenCalledTimes(1);
    });
});

describe('recoverFromInstall', () => {
    const run = async (isQuitByPerson: boolean) => {
        const guard = new QuitGuard(() => {});
        if (isQuitByPerson) guard.quitStarted();
        const order: string[] = [];
        await recoverFromInstall({
            guard,
            forget: (byPerson) => order.push(`forget:${byPerson}`),
            ensureQuickRunning: async () => void order.push('quick'),
            quit: () => order.push('quit'),
        });
        return order;
    };

    it('endsInARealQuitAfterYakQuickRunsWhenThePersonQuit', async () => expect(await run(true)).toEqual(['forget:true', 'quick', 'quit']));
    it('keepsTheAppRunningWhenTheIdleInstallFailed', async () => expect(await run(false)).toEqual(['forget:false', 'quick']));
});

describe('isUpdateInstallable', () => {
    it('needsTheVersionAndTheStagedUpdate', () => {
        expect(isUpdateInstallable({ readyVersion: '1.0.1', isUpdateStaged: true })).toBe(true);
        expect(isUpdateInstallable({ readyVersion: '1.0.1', isUpdateStaged: false })).toBe(false);
        expect(isUpdateInstallable({ readyVersion: null, isUpdateStaged: true })).toBe(false);
    });
});

describe('ShutdownFlag', () => {
    it('countsRightAfterAShutdownAndStopsAfter30Seconds', () => {
        vi.useFakeTimers();
        const flag = new ShutdownFlag();
        expect(flag.isActive).toBe(false);
        flag.markShutdown();
        expect(flag.isActive).toBe(true);
        vi.advanceTimersByTime(29_999);
        expect(flag.isActive).toBe(true);
        vi.advanceTimersByTime(1);
        expect(flag.isActive).toBe(false);
        vi.useRealTimers();
    });
});
