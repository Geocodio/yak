import { describe, expect, it, vi } from 'vitest';
import { decideShowWindow, decideWindowClose, QuitGuard, restartToUpdate } from '../windowClose';

it('hides the window on macOS unless the app is quitting', () => {
    expect(decideWindowClose(false, 'darwin')).toBe('hide');
    expect(decideWindowClose(true, 'darwin')).toBe('close');
    expect(decideWindowClose(false, 'linux')).toBe('close');
});

it('quitsInsteadOfShowingADestroyedWindow', () => {
    expect(decideShowWindow(false)).toBe('show');
    expect(decideShowWindow(true)).toBe('quit');
});

describe('restart to update', () => {
    it('marksTheAppAsQuittingBeforeTheInstallerClosesTheWindow', () => {
        const order: string[] = [];
        const guard = new QuitGuard(() => order.push('saved'));
        restartToUpdate({
            isAllowed: true,
            guard,
            // The installer closes the window while it runs; the window must close for real then.
            restart: () => order.push(`closed:${guard.closeDecision('darwin')}`),
        });
        expect(order).toEqual(['saved', 'closed:close']);
    });

    it('doesNothingWhenTheSenderOrTheUpdateIsNotReady', () => {
        const guard = new QuitGuard(() => undefined);
        const restart = vi.fn();
        restartToUpdate({ isAllowed: false, guard, restart });
        expect(restart).not.toHaveBeenCalled();
        expect(guard.closeDecision('darwin')).toBe('hide');
    });
});
