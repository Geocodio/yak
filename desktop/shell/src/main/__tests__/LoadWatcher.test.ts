import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { LoadWatcher } from '../connection/LoadWatcher';
import { Notices } from '../notices/Notices';
import { FakeView, fakeNoticeDependencies } from './fakes';

describe('LoadWatcher', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    function setup() {
        const { dependencies } = fakeNoticeDependencies();
        const notices = new Notices(dependencies);
        const watcher = new LoadWatcher({
            showNotice: (tabId, page, installation, extraQuery) => notices.show(tabId, page, installation, extraQuery),
            removeNotice: (tabId) => notices.remove(tabId),
            noticeKindOf: (tabId) => notices.kindOf(tabId),
        });
        const view = new FakeView();
        watcher.watch(1, view, { url: 'https://yak.example.test' }, () => ({ name: 'Acme' }), false);
        const fail = (errorCode = -105): boolean => view.webContents.emit('did-fail-load', {}, errorCode, 'desc', 'https://yak.example.test/tasks', true);
        return { notices, view, fail };
    }

    it('aFailedLoadFollowedByFinishLoadKeepsTheNoticeAndArmsARetry', () => {
        const { notices, view, fail } = setup();
        fail();
        // A refused load ends in did-finish-load (the empty error page) with no did-navigate.
        view.webContents.emit('did-finish-load');
        expect(notices.kindOf(1)).toBe('doesNotAnswer');
        expect(vi.getTimerCount()).toBe(1);
        vi.advanceTimersByTime(2000);
        expect(view.webContents.loadURL).toHaveBeenCalledWith('https://yak.example.test/tasks');
    });

    it('aCommittedNavigationClearsTheNoticeAndTheRetry', () => {
        const { notices, view, fail } = setup();
        fail();
        view.webContents.emit('did-navigate', {}, 'https://yak.example.test/tasks');
        expect(notices.kindOf(1)).toBeUndefined();
        expect(vi.getTimerCount()).toBe(0);
    });

    it('anAbortedLoadAndASubframeFailureShowNothing', () => {
        const { notices, view, fail } = setup();
        fail(-3);
        view.webContents.emit('did-fail-load', {}, -105, 'desc', 'https://yak.example.test/frame', false);
        expect(notices.kindOf(1)).toBeUndefined();
    });

    it('aFailedRedeemIsLeftToSignIn', () => {
        const { notices, view } = setup();
        view.webContents.emit('did-fail-load', {}, -105, 'desc', 'https://yak.example.test/desktop/session', true);
        expect(notices.kindOf(1)).toBeUndefined();
    });

    it('aDestroyedViewStopsTheRetry', () => {
        const { view, fail } = setup();
        fail();
        view.webContents.emit('destroyed');
        expect(vi.getTimerCount()).toBe(0);
    });
});
