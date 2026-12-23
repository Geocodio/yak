import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Notices } from '../notices/Notices';
import type { Installation } from '../quick/QuickLink';
import { SignInController } from '../signIn/SignInController';
import type { Notice } from '../signIn/signInPolicy';
import { FakeView, fakeNoticeDependencies } from './fakes';

const installation: Installation = {
    id: 'installation-a',
    name: 'Acme',
    url: 'https://yak.example.test',
    letter: 'A',
    state: 'ready',
    previewHostSuffix: null,
};

describe('SignInController', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    function setup(redeemOutcome: Notice | null = null) {
        const { dependencies } = fakeNoticeDependencies({ tabIds: [1, 2] });
        const notices = new Notices(dependencies);
        const views = new Map<number, FakeView>([
            [1, new FakeView()],
            [2, new FakeView()],
        ]);
        const redeem = vi.fn(() => Promise.resolve(redeemOutcome));
        const retryQuick = vi.fn();
        const signIn = new SignInController({
            notices,
            redeem,
            retryQuick,
            viewOf: (tabId) => views.get(tabId),
            installationOfTab: () => installation,
            now: () => Date.now(),
        });
        for (const [tabId, view] of views) signIn.watch(tabId, view, installation);
        const landOnLogin = (tabId: number): void => {
            views.get(tabId)!.webContents.emit('did-redirect-navigation', { isMainFrame: true, url: `${installation.url}/login` });
        };
        return { notices, views, redeem, retryQuick, signIn, landOnLogin };
    }

    it('aRedeemThatAnswersQuickUnavailableStartsYakQuickAgain', async () => {
        const { notices, retryQuick, landOnLogin } = setup('quickUnavailable');
        landOnLogin(1);
        await vi.waitFor(() => expect(notices.kindOf(1)).toBe('quickDidNotStart'));
        expect(retryQuick).toHaveBeenCalledTimes(1);
    });

    it.each(['signedOut', 'couldNotSignIn'] as const)('landingSignedInRemoves%sNotice', (page) => {
        const { notices, views } = setup();
        notices.show(1, page, installation);
        views.get(1)!.webContents.emit('did-navigate', {}, `${installation.url}/tasks`);
        expect(notices.kindOf(1)).toBeUndefined();
    });

    it('landingSignedInKeepsAnotherNotice', () => {
        const { notices, views } = setup();
        notices.show(1, 'doesNotAnswer', installation);
        views.get(1)!.webContents.emit('did-navigate', {}, `${installation.url}/tasks`);
        expect(notices.kindOf(1)).toBe('doesNotAnswer');
    });

    it('aWaiterOfAFailedRedeemShowsTheOwnersNoticeAndResumesWhenTheListChanges', async () => {
        const { notices, views, signIn, landOnLogin } = setup('signedOut');
        landOnLogin(1);
        landOnLogin(2);
        await vi.waitFor(() => expect(notices.kindOf(2)).toBe('signedOut'));
        expect(notices.kindOf(1)).toBe('signedOut');
        signIn.resumeSignedOut();
        expect(notices.kindOf(1)).toBeUndefined();
        expect(notices.kindOf(2)).toBeUndefined();
        expect(views.get(1)!.webContents.loadURL).toHaveBeenCalledWith(`${installation.url}/`);
        expect(views.get(2)!.webContents.loadURL).toHaveBeenCalledWith(`${installation.url}/`);
    });

    it('aTabThatTriesAgainDuringASlowRedeemSignsInAnew', () => {
        const { views, redeem, signIn, landOnLogin } = setup();
        redeem.mockReturnValue(new Promise(() => undefined));
        landOnLogin(1);
        signIn.resumeTab(1);
        views.get(1)!.webContents.emit('did-start-navigation', { isMainFrame: true, isSameDocument: false, url: `${installation.url}/tasks` });
        landOnLogin(1);
        expect(redeem).toHaveBeenCalledTimes(2);
    });

    it('aWaiterTakesOverWhenTheOwnerTriesAgain', () => {
        const { views, redeem, signIn, landOnLogin } = setup();
        redeem.mockReturnValue(new Promise(() => undefined));
        landOnLogin(1);
        landOnLogin(2);
        expect(redeem).toHaveBeenCalledTimes(1);
        signIn.resumeTab(1);
        expect(redeem).toHaveBeenCalledTimes(2);
        expect(redeem).toHaveBeenLastCalledWith(views.get(2), installation, '/');
    });

    it('aRedeemThatThrowsShowsCouldNotSignIn', async () => {
        const { notices, redeem, landOnLogin } = setup();
        redeem.mockRejectedValueOnce(new Error('boom'));
        landOnLogin(1);
        await vi.waitFor(() => expect(notices.kindOf(1)).toBe('couldNotSignIn'));
    });
});
