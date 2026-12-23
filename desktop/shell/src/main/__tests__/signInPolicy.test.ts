import { afterEach, describe, expect, it, vi } from 'vitest';
import { SessionKeeper } from '../signIn/SessionKeeper';
import {
    isSignInPage,
    decideSignIn,
    eventForNavigation,
    initialSignInState,
    markRedeemed,
    noticeForError,
    observeStart,
    pageForNotice,
    quickStartNotice,
    isAbortedLoad,
    RedeemQueue,
    restoredTabUrl,
    safeWantedPath,
    tabsShowing,
    tabUrlFor,
} from '../signIn/signInPolicy';

const installationUrl = 'https://yak.example.test';
const login = { kind: 'landedOnLogin', wantedPath: '/threads/7' } as const;

describe('decideSignIn', () => {
    it('aTabThatLandsOnLoginRedeemsForThePathItWanted', () => {
        expect(decideSignIn(initialSignInState, login, 1000)).toEqual({ action: 'redeem', path: '/threads/7' });
    });

    it('doesNothingOnAPageThatIsNotLogin', () => {
        expect(decideSignIn(initialSignInState, { kind: 'landedElsewhere' }, 1000)).toEqual({ action: 'none' });
    });

    it('aSecondLoginWithinThirtySecondsShowsCouldNotSignIn', () => {
        const state = markRedeemed(initialSignInState, 1000);
        expect(decideSignIn(state, login, 30_999)).toEqual({ action: 'showNotice', notice: 'couldNotSignIn' });
    });

    it('aLoginAfterThirtySecondsRedeemsAgain', () => {
        const state = markRedeemed(initialSignInState, 1000);
        expect(decideSignIn(state, login, 31_000)).toEqual({ action: 'redeem', path: '/threads/7' });
    });
});

describe('the wanted path', () => {
    it('theWantedPathIsTheLastPathBeforeTheRedirect', () => {
        const started = observeStart(initialSignInState, `${installationUrl}/threads/7?tab=2`, installationUrl);
        const event = eventForNavigation(started, `${installationUrl}/login`, installationUrl);
        expect(event).toEqual({ kind: 'landedOnLogin', wantedPath: '/threads/7?tab=2' });
    });

    it('aDirectLoadOfLoginWantsTheHomePage', () => {
        const started = observeStart(initialSignInState, `${installationUrl}/login`, installationUrl);
        expect(eventForNavigation(started, `${installationUrl}/login`, installationUrl)).toEqual({
            kind: 'landedOnLogin',
            wantedPath: '/',
        });
    });

    it('theRedeemRequestIsNotAPageThePersonWanted', () => {
        expect(observeStart(initialSignInState, `${installationUrl}/desktop/session`, installationUrl)).toBe(initialSignInState);
    });

    it('ignoresOtherOrigins', () => {
        expect(observeStart(initialSignInState, 'https://other.test/x', installationUrl)).toBe(initialSignInState);
        expect(eventForNavigation(initialSignInState, 'https://other.test/login', installationUrl)).toBeNull();
    });
});

describe('noticeForError', () => {
    it.each([
        ['signedOut', 'signedOut'],
        ['quickUnavailable', 'quickUnavailable'],
        ['tooOld', 'tooOld'],
        ['unknownInstallation', 'couldNotSignIn'],
        ['unreachable', 'couldNotSignIn'],
        ['refused', 'couldNotSignIn'],
    ] as const)('%s shows %s', (error, notice) => {
        expect(noticeForError(error)).toBe(notice);
    });
});

describe('redeeming', () => {
    const installation = { id: 'abc', url: installationUrl };

    it('aCodeIsNeverPutInAUrl', async () => {
        const loadURL = vi.fn(() => Promise.resolve());
        const keeper = new SessionKeeper({
            sessionCode: () => Promise.resolve({ redeemUrl: `${installationUrl}/desktop/session`, code: 's3cret+/=' }),
        });
        expect(await keeper.redeem({ webContents: { loadURL } }, installation, '/')).toBeNull();
        const [url, options] = loadURL.mock.calls[0] as unknown as [string, { postData: { bytes: Buffer }[]; extraHeaders: string }];
        expect(url).toBe(`${installationUrl}/desktop/session`);
        expect(options.postData[0].bytes.toString()).toBe('code=s3cret%2B%2F%3D');
        expect(options.extraHeaders).toBe('Content-Type: application/x-www-form-urlencoded');
    });

    it('returnsTheNoticeOfAnError', async () => {
        const loadURL = vi.fn();
        const keeper = new SessionKeeper({ sessionCode: () => Promise.resolve({ error: 'signedOut' }) });
        expect(await keeper.redeem({ webContents: { loadURL } }, installation, '/')).toBe('signedOut');
        expect(loadURL).not.toHaveBeenCalled();
    });

    it('neverPostsACodeToAnotherOrigin', async () => {
        const loadURL = vi.fn();
        const keeper = new SessionKeeper({ sessionCode: () => Promise.resolve({ redeemUrl: 'https://evil.test/desktop/session', code: 'c' }) });
        expect(await keeper.redeem({ webContents: { loadURL } }, installation, '/')).toBe('couldNotSignIn');
        expect(loadURL).not.toHaveBeenCalled();
    });
});

describe('Yak Quick starting', () => {
    it('showsStartingYakQuickThenDidNotStart', () => {
        expect(quickStartNotice('pending')).toBe('startingQuick');
        expect(quickStartNotice('unavailable')).toBe('quickDidNotStart');
        expect(quickStartNotice('running')).toBeNull();
    });

    it('aQuickThatDiesMidSessionReadsAsDidNotStart', () => {
        expect(pageForNotice('quickUnavailable')).toBe('quickDidNotStart');
        expect(pageForNotice('tooOld')).toBe('tooOld');
    });
});

describe('safeWantedPath', () => {
    it.each([
        ['//evil.example.test/x'],
        ['/\\evil'],
        ['https://evil.example.test'],
        ['javascript:alert(1)'],
        [`/${'a'.repeat(10_000)}`],
        ['/a\nb'],
        ['/..//evil.example.test/x'],
        ['/.//evil.example.test'],
        ['/%2e%2e//evil.example.test'],
    ])('%s becomes the home page', (candidate) => {
        expect(safeWantedPath(candidate, installationUrl)).toBe('/');
    });

    it('keepsANormalPath', () => {
        expect(safeWantedPath('/threads/12?tab=log', installationUrl)).toBe('/threads/12?tab=log');
    });

    it('theWantedPathOfALoginEventIsChecked', () => {
        const state = { wantedPath: '//evil.example.test/x', lastRedeemAt: null };
        expect(eventForNavigation(state, `${installationUrl}/login`, installationUrl)).toEqual({ kind: 'landedOnLogin', wantedPath: '/' });
    });
});

describe('a refused redeem', () => {
    const state = { wantedPath: '/threads/7', lastRedeemAt: 1000 };

    it('isACommitOfTheRedeemPage', () => {
        const event = eventForNavigation(state, `${installationUrl}/desktop/session`, installationUrl);
        expect(event).toEqual({ kind: 'redeemFailed' });
        expect(decideSignIn(state, event!, 99_999_999)).toEqual({ action: 'showNotice', notice: 'couldNotSignIn' });
    });

    it('neverBecomesTheTabAddress', () => {
        expect(tabUrlFor(`${installationUrl}/desktop/session`, state, installationUrl)).toBe(`${installationUrl}/threads/7`);
        expect(tabUrlFor(`${installationUrl}/threads/2`, state, installationUrl)).toBe(`${installationUrl}/threads/2`);
    });
});

describe('tabsShowing', () => {
    const entries = [
        { tabId: 1, installationId: 'a', page: 'signedOut' as const },
        { tabId: 2, installationId: 'b', page: 'signedOut' as const },
        { tabId: 3, installationId: 'a', page: 'quickDidNotStart' as const },
        { tabId: 4, installationId: null, page: 'quickDidNotStart' as const },
    ];

    it('findsTheSignedOutTabsOfOneInstallation', () => {
        expect(tabsShowing(entries, ['signedOut'], 'a')).toEqual([1]);
    });

    it('findsEveryTabWithTheSameQuickNotice', () => {
        expect(tabsShowing(entries, ['quickDidNotStart'])).toEqual([3, 4]);
    });
});

describe('RedeemQueue', () => {
    afterEach(() => vi.useRealTimers());

    it('letsOneTabRedeemAndTheOthersWait', () => {
        const queue = new RedeemQueue(vi.fn());
        expect(queue.request('a', 1)).toBe('start');
        expect(queue.request('a', 2)).toBe('wait');
        expect(queue.request('a', 3)).toBe('wait');
        expect(queue.request('b', 4)).toBe('start');
        expect(queue.finish('a', 2)).toBeNull();
        expect(queue.finish('a', 1)).toEqual([2, 3]);
        expect(queue.request('a', 5)).toBe('start');
    });

    it('aFlightThatNeverLandsFailsItsTabsAfterThirtySeconds', () => {
        vi.useFakeTimers();
        const onExpired = vi.fn();
        const queue = new RedeemQueue(onExpired);
        queue.request('a', 1);
        queue.request('a', 2);
        vi.advanceTimersByTime(29_999);
        expect(onExpired).not.toHaveBeenCalled();
        vi.advanceTimersByTime(1);
        expect(onExpired).toHaveBeenCalledWith('a', [1, 2]);
        expect(queue.request('a', 3)).toBe('start');
    });

    it('aFinishedFlightDoesNotExpire', () => {
        vi.useFakeTimers();
        const onExpired = vi.fn();
        const queue = new RedeemQueue(onExpired);
        queue.request('a', 1);
        queue.finish('a', 1);
        vi.advanceTimersByTime(60_000);
        expect(onExpired).not.toHaveBeenCalled();
    });

    it('aClosedOwnerHandsTheFlightToTheFirstWaiter', () => {
        const queue = new RedeemQueue(vi.fn());
        queue.request('a', 1);
        queue.request('a', 2);
        queue.request('a', 3);
        expect(queue.drop(1)).toEqual({ installationId: 'a', nextOwnerTabId: 2 });
        expect(queue.request('a', 4)).toBe('wait');
        expect(queue.finish('a', 2)).toEqual([3, 4]);
    });

    it('aClosedWaiterLeavesAndALoneOwnerEndsTheFlight', () => {
        const queue = new RedeemQueue(vi.fn());
        queue.request('a', 1);
        queue.request('a', 2);
        expect(queue.drop(2)).toBeNull();
        expect(queue.drop(1)).toEqual({ installationId: 'a', nextOwnerTabId: null });
        expect(queue.request('a', 3)).toBe('start');
    });
});

describe('a failed redeem load', () => {
    it('failsTheOwnerAndSoItsWaiters', async () => {
        const keeper = new SessionKeeper({
            sessionCode: () => Promise.resolve({ redeemUrl: `${installationUrl}/desktop/session`, code: 'c' }),
        });
        const loadURL = vi.fn(() => Promise.reject(new Error('ERR_NAME_NOT_RESOLVED (-105) loading')));
        expect(await keeper.redeem({ webContents: { loadURL } }, { id: 'a', url: installationUrl }, '/')).toBe('couldNotSignIn');
        expect(isAbortedLoad(Object.assign(new Error('ERR_ABORTED (-3) loading'), { errno: -3, code: 'ERR_ABORTED' }))).toBe(true);
        expect(isAbortedLoad(Object.assign(new Error('ERR_FAILED (-2) loading'), { errno: -2, code: 'ERR_FAILED' }))).toBe(false);
        expect(isAbortedLoad(new Error('ERR_ABORTED'))).toBe(false);
    });
});

describe('restoredTabUrl', () => {
    it('keepsAPageOfTheInstallation', () => {
        expect(restoredTabUrl(`${installationUrl}/threads/7?tab=log`, installationUrl)).toBe(`${installationUrl}/threads/7?tab=log`);
    });

    it('keepsTheFragment', () => {
        expect(restoredTabUrl(`${installationUrl}/threads/7#message-3`, installationUrl)).toBe(`${installationUrl}/threads/7#message-3`);
    });

    it('sendsAForeignAddressToTheHomePage', () => {
        expect(restoredTabUrl('https://evil.example.test/x', installationUrl)).toBe(`${installationUrl}/`);
        expect(restoredTabUrl('javascript:alert(1)', installationUrl)).toBe(`${installationUrl}/`);
    });
});

describe('isSignInPage', () => {
    it.each([
        ['https://yak.example.test/login', true],
        ['https://yak.example.test/desktop/session', true],
        ['https://yak.example.test/threads/1', false],
        ['https://other.example.test/login', false],
    ])('%s is %s', (url, expected) => expect(isSignInPage(url, 'https://yak.example.test')).toBe(expected));
});
