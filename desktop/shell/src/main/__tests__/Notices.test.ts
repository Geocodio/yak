import { expect, it } from 'vitest';
import { Notices } from '../notices/Notices';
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
