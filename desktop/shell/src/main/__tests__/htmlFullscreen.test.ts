import { describe, expect, it } from 'vitest';
import { HtmlFullscreen } from '../htmlFullscreen';

function setup(options: { active?: number | null; windowFullScreen?: boolean } = {}) {
    const calls: string[] = [];
    const state: { active: number | null; windowFullScreen: boolean; afterLeave: (() => void) | null } = { afterLeave: null, active: options.active === undefined ? 1 : options.active, windowFullScreen: options.windowFullScreen ?? false };
    const fullscreen = new HtmlFullscreen({
        activeTabId: () => state.active,
        isWindowFullScreen: () => state.windowFullScreen,
        isWindowAlive: () => true,
        setWindowFullScreen: (value) => calls.push(`window:${value}`),
        setStripVisible: (value) => calls.push(`strip:${value}`),
        setNoticeVisible: (tabId, value) => calls.push(`notice:${tabId}:${value}`),
        exitPage: (tabId) => calls.push(`exitPage:${tabId}`),
        layout: () => calls.push('layout'),
        afterWindowLeavesFullScreen: (callback) => {
            calls.push('wait');
            state.afterLeave = callback;
        },
    });
    return { fullscreen, calls, state };
}

describe('HtmlFullscreen', () => {
    it('theActiveTabFillsTheWindowAndHidesTheStrip', () => {
        const { fullscreen, calls } = setup();
        fullscreen.enter(1);
        expect(calls).toEqual(['strip:false', 'notice:1:false', 'window:true', 'layout']);
        expect(fullscreen.tabId).toBe(1);
    });

    it('anotherTabIsToldToLeave', () => {
        const { fullscreen, calls } = setup();
        fullscreen.enter(2);
        expect(calls).toEqual(['exitPage:2']);
        expect(fullscreen.tabId).toBeNull();
    });

    it('leavingRestoresTheEarlierWindowFullScreenState', () => {
        const { fullscreen, calls } = setup({ windowFullScreen: true });
        fullscreen.enter(1);
        calls.length = 0;
        fullscreen.pageLeft(1);
        expect(calls).toEqual(['strip:true', 'notice:1:true', 'window:true', 'layout']);
    });

    it('leavingTheWindowFullScreenEndsThePageFullscreenOnce', () => {
        const { fullscreen, calls } = setup();
        fullscreen.enter(1);
        calls.length = 0;
        fullscreen.windowLeftFullScreen();
        // The event that the programmatic window:false causes arrives while nothing is left to leave.
        fullscreen.windowLeftFullScreen();
        expect(calls).toEqual(['exitPage:1', 'strip:true', 'notice:1:true', 'layout']);
    });

    it.each(['crash', 'destroyed', 'navigation'])('aPageThatIsGone (%s) clearsTheFullscreen', () => {
        const { fullscreen } = setup();
        fullscreen.enter(1);
        fullscreen.pageGone(1);
        expect(fullscreen.tabId).toBeNull();
    });

    it('aGoneOtherTabChangesNothing', () => {
        const { fullscreen } = setup();
        fullscreen.enter(1);
        fullscreen.pageGone(2);
        expect(fullscreen.tabId).toBe(1);
    });

    it('theirOwnExitFromOsFullScreenDoesNotPutTheWindowBackIn', () => {
        const { fullscreen, calls } = setup({ windowFullScreen: true });
        fullscreen.enter(1);
        calls.length = 0;
        fullscreen.windowLeftFullScreen();
        expect(calls).toEqual(['exitPage:1', 'strip:true', 'notice:1:true', 'layout']);
    });

    it('hidingAWindowNotInOsFullScreenHidesAtOnce', () => {
        const { fullscreen, calls } = setup();
        fullscreen.enter(1);
        calls.length = 0;
        const hide = () => calls.push('hide');
        fullscreen.hideWindow(hide);
        expect(calls).toEqual(['exitPage:1', 'strip:true', 'notice:1:true', 'layout', 'hide']);
    });

    it('hidingAWindowInOsFullScreenWaitsForItToLeave', () => {
        const { fullscreen, calls, state } = setup();
        fullscreen.enter(1);
        state.windowFullScreen = true;
        calls.length = 0;
        fullscreen.hideWindow(() => calls.push('hide'));
        expect(calls).toEqual(['exitPage:1', 'strip:true', 'notice:1:true', 'layout', 'wait', 'window:false']);
        state.afterLeave?.();
        expect(calls.at(-1)).toBe('hide');
    });

    it('aWindowShownAgainBeforeItLeavesFullScreenIsNotHidden', () => {
        const { fullscreen, calls, state } = setup();
        state.windowFullScreen = true;
        fullscreen.hideWindow(() => calls.push('hide'));
        fullscreen.cancelPendingHide();
        state.afterLeave?.();
        expect(calls).not.toContain('hide');
    });

    it('switchingTabsLeavesFullscreen', () => {
        const { fullscreen, state } = setup();
        fullscreen.enter(1);
        state.active = 2;
        fullscreen.activeChanged(2);
        expect(fullscreen.tabId).toBeNull();
    });
});
