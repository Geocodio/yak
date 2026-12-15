import { describe, expect, it } from 'vitest';
import { decideCrash, decideLoadFailure, nextRetryDelaySeconds } from '../connection/retrySchedule';

describe('retry schedule', () => {
    it('waits 2, 4, 8, 16, 30 seconds, then 60 for every later try', () => {
        expect([0, 1, 2, 3, 4, 5, 6, 40].map(nextRetryDelaySeconds)).toEqual([2, 4, 8, 16, 30, 60, 60, 60]);
    });

    it('aLoadFailureOfAnOpenPageKeepsThePage', () => {
        expect(decideLoadFailure(-105, false)).toBe('showNotice');
        expect(decideLoadFailure(-105, true)).toBe('ignore');
    });

    it('anAbortedLoadIsNotAFailure', () => {
        expect(decideLoadFailure(-3, false)).toBe('ignore');
    });

    it('aCrashReloadsOnceThenShowsCrashed', () => {
        expect(decideCrash(null, 1_000)).toBe('reload');
        expect(decideCrash(1_000, 20_000)).toBe('showCrashed');
        expect(decideCrash(1_000, 31_001)).toBe('reload');
    });
});
