import { describe, expect, it, vi } from 'vitest';
import { describeCheckOutcome, runUpdateCheck, type UpdateCheckDialog } from '../updateCheck';
import type { CheckOutcome } from '../updater';

describe('describeCheckOutcome', () => {
    it('upToDateNamesTheCurrentVersion', () => {
        expect(describeCheckOutcome({ kind: 'upToDate' }, '0.1.1')).toEqual({
            message: 'Yak is up to date',
            detail: 'Version 0.1.1 is the newest version.',
            buttons: ['OK'],
            restartButton: null,
        });
    });

    it('aReadyUpdateOffersARestart', () => {
        const dialog = describeCheckOutcome({ kind: 'ready', version: '0.2.0' }, '0.1.1');
        expect(dialog.message).toBe('Yak 0.2.0 is ready');
        expect(dialog.buttons).toEqual(['Restart to Update', 'Later']);
        expect(dialog.restartButton).toBe(0);
    });

    it('aDownloadOffersNoRestartYet', () => {
        const dialog = describeCheckOutcome({ kind: 'downloading', version: '0.2.0' }, '0.1.1');
        expect(dialog.message).toBe('Yak 0.2.0 is downloading');
        expect(dialog.restartButton).toBeNull();
    });

    it('aCopyThatCannotInstallSaysWhereToMoveIt', () => {
        const dialog = describeCheckOutcome({ kind: 'cannotInstall', version: '0.2.0' }, '0.1.1');
        expect(dialog.message).toBe('Yak 0.2.0 cannot install from here');
        expect(dialog.detail).toContain('Applications folder');
        expect(dialog.restartButton).toBeNull();
    });

    it('aFailureAndAMissingUpdaterSaySo', () => {
        expect(describeCheckOutcome({ kind: 'failed' }, '0.1.1').message).toBe('Yak could not check for updates');
        expect(describeCheckOutcome(null, '0.1.1').message).toBe('This copy of Yak does not check for updates');
    });
});

describe('runUpdateCheck', () => {
    const run = (outcome: CheckOutcome | null, chosen: number) => {
        const shown: UpdateCheckDialog[] = [];
        const restartToUpdate = vi.fn();
        const done = runUpdateCheck({
            checkNow: outcome === null ? null : async () => outcome,
            currentVersion: '0.1.1',
            showDialog: async (dialog) => {
                shown.push(dialog);
                return chosen;
            },
            restartToUpdate,
        });
        return { done, shown, restartToUpdate };
    };

    it('restartsWhenThePersonChoosesRestart', async () => {
        const { done, restartToUpdate } = run({ kind: 'ready', version: '0.2.0' }, 0);
        await done;
        expect(restartToUpdate).toHaveBeenCalledTimes(1);
    });

    it('laterDoesNotRestart', async () => {
        const { done, restartToUpdate } = run({ kind: 'ready', version: '0.2.0' }, 1);
        await done;
        expect(restartToUpdate).not.toHaveBeenCalled();
    });

    it('okOnAnyOtherAnswerNeverRestarts', async () => {
        for (const outcome of [{ kind: 'upToDate' } as const, { kind: 'failed' } as const, null]) {
            const { done, shown, restartToUpdate } = run(outcome, 0);
            await done;
            expect(shown).toHaveLength(1);
            expect(restartToUpdate).not.toHaveBeenCalled();
        }
    });
});
