import { describe, expect, it, vi } from 'vitest';
import { SessionKeeper } from '../signIn/SessionKeeper';
import {
    decideSignIn,
    eventForNavigation,
    initialSignInState,
    markRedeemed,
    noticeForError,
    observeStart,
    pageForNotice,
    quickStartNotice,
    redeemRequest,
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
        expect(redeemRequest(url, 'x').url).not.toContain('code');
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
