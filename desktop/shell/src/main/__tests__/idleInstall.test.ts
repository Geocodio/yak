import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { decideKeptHidden, consumeUpdateMarker, decideIdleInstall, startIdleInstallWatcher, writeUpdateMarker } from '../idleInstall';

const HOUR = 60 * 60 * 1000;
const now = 100 * HOUR;
const ready = { updateReadyAt: now - 30 * HOUR, windowHiddenSince: now - 24 * HOUR, systemIdleSeconds: 600, now };

describe('decideIdleInstall', () => {
    it('installsAtADayHiddenAndTenMinutesIdle', () => expect(decideIdleInstall(ready)).toBe(true));
    it('waitsWhenTheWindowWasShown23HoursAgo', () => expect(decideIdleInstall({ ...ready, windowHiddenSince: now - 23 * HOUR })).toBe(false));
    it('waitsWhenIdleFor599Seconds', () => expect(decideIdleInstall({ ...ready, systemIdleSeconds: 599 })).toBe(false));
    it('waitsWithNoUpdate', () => expect(decideIdleInstall({ ...ready, updateReadyAt: null })).toBe(false));
    it('waitsWhileTheWindowIsShown', () => expect(decideIdleInstall({ ...ready, windowHiddenSince: null })).toBe(false));
});

describe('after update marker', () => {
    let directory: string;
    beforeEach(() => {
        directory = fs.mkdtempSync(path.join(os.tmpdir(), 'yak-idle-'));
    });
    afterEach(() => fs.rmSync(directory, { recursive: true, force: true }));

    it('reportsTheMarkerOnceAndDeletesIt', () => {
        writeUpdateMarker(directory, 'after-update');
        expect(consumeUpdateMarker(directory)).toBe('after-update');
        expect(consumeUpdateMarker(directory)).toBeNull();
    });
    it('tellsTheQuitMarkerApart', () => {
        writeUpdateMarker(directory, 'quit-after-update');
        expect(consumeUpdateMarker(directory)).toBe('quit-after-update');
        expect(fs.readdirSync(directory)).toEqual([]);
    });
    it('prefersTheQuitMarkerAndDeletesBoth', () => {
        writeUpdateMarker(directory, 'after-update');
        writeUpdateMarker(directory, 'quit-after-update');
        expect(consumeUpdateMarker(directory)).toBe('quit-after-update');
        expect(fs.readdirSync(directory)).toEqual([]);
    });
    it('ignoresAMarkerOlderThanTwoMinutes', () => {
        writeUpdateMarker(directory, 'quit-after-update', 1000);
        expect(consumeUpdateMarker(directory, 1000 + 2 * 60 * 1000 + 1)).toBeNull();
        expect(fs.readdirSync(directory)).toEqual([]);
    });
    it('usesAMarkerFromTheLastTwoMinutes', () => {
        writeUpdateMarker(directory, 'after-update', 1000);
        expect(consumeUpdateMarker(directory, 1000 + 60 * 1000)).toBe('after-update');
    });
    it('neverThrowsWhenTheMarkerCannotBeWritten', () => expect(() => writeUpdateMarker(path.join(directory, 'missing', 'deeper'), 'after-update')).not.toThrow());
    it('startsNormallyWithNoMarker', () => expect(consumeUpdateMarker(directory)).toBeNull());
});

describe('startIdleInstallWatcher', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    it('installsOnTheFirstCheckThatPasses', () => {
        let idle = 0;
        const install = vi.fn();
        const watcher = startIdleInstallWatcher({ systemIdleSeconds: () => idle, install });
        watcher.updateReady();
        vi.advanceTimersByTime(24 * HOUR);
        expect(install).not.toHaveBeenCalled();
        idle = 700;
        vi.advanceTimersByTime(10 * 60 * 1000);
        expect(install).toHaveBeenCalledTimes(1);
    });
    it('countsTheHiddenDayFromTheLastHide', () => {
        const install = vi.fn();
        const watcher = startIdleInstallWatcher({ systemIdleSeconds: () => 9999, install });
        watcher.updateReady();
        vi.advanceTimersByTime(20 * HOUR);
        watcher.windowShown();
        watcher.windowHidden();
        vi.advanceTimersByTime(23 * HOUR);
        expect(install).not.toHaveBeenCalled();
        vi.advanceTimersByTime(HOUR);
        expect(install).toHaveBeenCalledTimes(1);
    });
});

describe('decideKeptHidden', () => {
    it('suppressesAShowThatIsNotRequired', () => expect(decideKeptHidden({ isKeptHidden: true, isRequired: false })).toEqual({ suppress: true, isKeptHidden: true }));
    it('letsOnboardingOrAnErrorShowAndClearsTheFlag', () => expect(decideKeptHidden({ isKeptHidden: true, isRequired: true })).toEqual({ suppress: false, isKeptHidden: false }));
    it('neverSuppressesOnceCleared', () => expect(decideKeptHidden({ isKeptHidden: false, isRequired: false }).suppress).toBe(false));
});

describe('installing again after a failed attempt', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());
    it('triesAgainWhileTheUpdateIsStillWaiting', () => {
        const install = vi.fn();
        const watcher = startIdleInstallWatcher({ systemIdleSeconds: () => 9999, install });
        watcher.updateReady();
        watcher.windowHidden();
        vi.advanceTimersByTime(24 * HOUR + 10 * 60 * 1000);
        const first = install.mock.calls.length;
        vi.advanceTimersByTime(10 * 60 * 1000);
        expect(install.mock.calls.length).toBe(first + 1);
    });
});

describe('a failing install', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    it('logsTheFailureAndTriesAgainAtTheNextCheck', async () => {
        const log = vi.spyOn(console, 'error').mockImplementation(() => {});
        const install = vi.fn(() => Promise.reject(new Error('boom')));
        const watcher = startIdleInstallWatcher({ systemIdleSeconds: () => 9999, install });
        watcher.updateReady();
        await vi.advanceTimersByTimeAsync(24 * HOUR + 10 * 60 * 1000);
        const first = install.mock.calls.length;
        await vi.advanceTimersByTimeAsync(10 * 60 * 1000);
        expect(first).toBeGreaterThan(0);
        expect(install.mock.calls.length).toBe(first + 1);
        expect(log).toHaveBeenCalled();
        watcher.stop();
        log.mockRestore();
    });
});
