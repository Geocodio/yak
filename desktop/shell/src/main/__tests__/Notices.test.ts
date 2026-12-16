import { expect, it } from 'vitest';
import { handleNoticeAction, Notices } from '../notices/Notices';
import { vi } from 'vitest';
import { fakeNoticeDependencies, type FakeView } from './fakes';

it('aNoticeShownWhileItsTabIsInFullscreenStaysHidden', () => {
    const { dependencies, created } = fakeNoticeDependencies({ heldHiddenTabIds: [1] });
    new Notices(dependencies).show(1, 'startingQuick', null);
    const view: FakeView = created[0];
    expect(view.visible).toBe(false);
    expect(view.webContents.focus).not.toHaveBeenCalled();
});

it('aNoticeOfTheActiveTabShowsAndTakesTheFocus', () => {
    const { dependencies, created } = fakeNoticeDependencies();
    new Notices(dependencies).show(1, 'startingQuick', null);
    expect(created[0].visible).toBe(true);
    expect(created[0].webContents.focus).toHaveBeenCalled();
});

it('theOpenYakQuickButtonAsksYakQuickToOpenItsConnectWindow', () => {
    const openConnect = vi.fn(() => Promise.resolve());
    const retryQuick = vi.fn();
    handleNoticeAction(
        { hasTab: () => true, kindOf: () => 'quickStoreUnreadable', openConnect, retryNow: vi.fn(), retryQuick, resumeTab: vi.fn() },
        1,
        'openQuick',
    );
    expect(openConnect).toHaveBeenCalledTimes(1);
    expect(retryQuick).not.toHaveBeenCalled();
});
