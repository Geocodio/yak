import { expect, it } from 'vitest';
import { decideWindowClose } from '../windowClose';

it('hides the window on macOS unless the app is quitting', () => {
    expect(decideWindowClose(false, 'darwin')).toBe('hide');
    expect(decideWindowClose(true, 'darwin')).toBe('close');
    expect(decideWindowClose(false, 'linux')).toBe('close');
});
