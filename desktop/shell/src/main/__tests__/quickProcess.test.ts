import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { describe, expect, it, vi } from 'vitest';
import { QuickLink } from '../quick/QuickLink';
import { ensureQuickRunning, quickAppPath, quickSocketPath, shouldRegisterLoginItem, type Clock } from '../quick/quickProcess';

/** A clock whose sleep moves its own time, so a wait costs no real time. */
function fakeClock(): Clock & { elapsed: () => number } {
    let now = 0;
    return {
        now: () => now,
        sleep: (milliseconds) => {
            now += milliseconds;
            return Promise.resolve();
        },
        elapsed: () => now,
    };
}

const unavailable = { error: 'quickUnavailable' } as const;
const empty = { installations: [], defaultInstallation: null };

describe('ensureQuickRunning', () => {
    it('doesNotStartQuickWhenItAnswers', async () => {
        const start = vi.fn(() => Promise.resolve());
        const link = { installations: vi.fn(() => Promise.resolve(empty)) };
        expect(await ensureQuickRunning(link, start, fakeClock())).toBe('running');
        expect(start).not.toHaveBeenCalled();
    });

    it('startsQuickWhenTheSocketIsMissingAndWaitsUpToTenSeconds', async () => {
        const clock = fakeClock();
        const start = vi.fn(() => Promise.resolve());
        const link = {
            installations: vi.fn(() => Promise.resolve(clock.now() >= 3000 ? empty : unavailable)),
        };
        expect(await ensureQuickRunning(link, start, clock)).toBe('running');
        expect(start).toHaveBeenCalledTimes(1);
        expect(clock.elapsed()).toBeGreaterThanOrEqual(3000);
        expect(clock.elapsed()).toBeLessThan(10_000);
    });

    it('aStaleSocketFileCountsAsNotRunning', async () => {
        const folder = fs.mkdtempSync(path.join(os.tmpdir(), 'qproc-'));
        const stale = path.join(folder, 'desktop.sock');
        fs.writeFileSync(stale, '');
        const link = new QuickLink(stale);
        const start = vi.fn(() => Promise.resolve());
        try {
            expect(await ensureQuickRunning(link, start, fakeClock())).toBe('unavailable');
            expect(start).toHaveBeenCalledTimes(1);
        } finally {
            link.close();
            fs.rmSync(folder, { recursive: true, force: true });
        }
    });

    it('givesUpAfterTenSecondsWithUnavailable', async () => {
        const clock = fakeClock();
        const link = { installations: vi.fn(() => Promise.resolve(unavailable)) };
        expect(await ensureQuickRunning(link, () => Promise.resolve(), clock)).toBe('unavailable');
        expect(clock.elapsed()).toBeGreaterThanOrEqual(10_000);
        expect(clock.elapsed()).toBeLessThan(11_000);
    });

    it('aStartThatFailsIsUnavailableWithoutWaiting', async () => {
        const clock = fakeClock();
        const link = { installations: vi.fn(() => Promise.resolve(unavailable)) };
        expect(await ensureQuickRunning(link, () => Promise.reject(new Error('no app')), clock)).toBe('unavailable');
        expect(clock.elapsed()).toBe(0);
    });
});

describe('quick paths and login item', () => {
    it('theSocketLivesInTheApplicationSupportFolderOfQuick', () => {
        expect(quickSocketPath('/Users/me', 'build.yak.quick.debug')).toBe(
            '/Users/me/Library/Application Support/build.yak.quick.debug/desktop.sock',
        );
    });

    it('packagedBuildsOpenTheEmbeddedQuickAndDevelopmentUsesTheEnvironment', () => {
        expect(quickAppPath({ isPackaged: true, resourcesPath: '/Applications/Yak.app/Contents/Resources', environment: {} })).toBe(
            '/Applications/Yak.app/Contents/Library/LoginItems/Yak Quick.app',
        );
        expect(quickAppPath({ isPackaged: false, resourcesPath: '/x', environment: { YAK_QUICK_APP: '/dev/Yak Quick.app' } })).toBe(
            '/dev/Yak Quick.app',
        );
        expect(quickAppPath({ isPackaged: false, resourcesPath: '/x', environment: {} })).toBeNull();
    });

    it('onlyANeverRegisteredLoginItemIsRegistered', () => {
        expect(shouldRegisterLoginItem('not-registered')).toBe(true);
        for (const status of ['enabled', 'requires-approval', 'not-found']) {
            expect(shouldRegisterLoginItem(status)).toBe(false);
        }
    });
});
