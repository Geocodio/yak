import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { consumeAfterUpdateMarker, decideIdleInstall, startIdleInstallWatcher, writeAfterUpdateMarker } from '../idleInstall';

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

    it('keepsTheWindowHiddenOnceAndDeletesTheMarker', () => {
        writeAfterUpdateMarker(directory);
        expect(consumeAfterUpdateMarker(directory, [])).toBe(true);
        expect(consumeAfterUpdateMarker(directory, [])).toBe(false);
    });
    it('keepsTheWindowHiddenWithTheRelaunchArgument', () => {
        expect(consumeAfterUpdateMarker(directory, ['Yak', '--yak-after-update'])).toBe(true);
    });
    it('startsNormallyWithNeither', () => expect(consumeAfterUpdateMarker(directory, ['Yak'])).toBe(false));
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
        vi.advanceTimersByTime(HOUR);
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
