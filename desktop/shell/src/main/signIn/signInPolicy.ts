import type { QuickError } from '../quick/QuickLink';

export type Notice = 'couldNotSignIn' | 'signedOut' | 'quickUnavailable' | 'tooOld';

export type TabSignInState = {
    /** Path and query of the last page the tab asked for that was not the login page. */
    wantedPath: string;
    /** When the tab last asked for a code, so a login that follows a redeem is not redeemed again. */
    lastRedeemAt: number | null;
};

export type SignInEvent = { kind: 'landedOnLogin'; wantedPath: string } | { kind: 'landedElsewhere' };

export type SignInDecision =
    | { action: 'redeem'; path: string }
    | { action: 'showNotice'; notice: Notice }
    | { action: 'none' };

export const redeemWindowMilliseconds = 30_000;

export const initialSignInState: TabSignInState = { wantedPath: '/', lastRedeemAt: null };

export function decideSignIn(state: TabSignInState, event: SignInEvent, now: number): SignInDecision {
    if (event.kind === 'landedElsewhere') {
        return { action: 'none' };
    }
    if (state.lastRedeemAt !== null && now - state.lastRedeemAt < redeemWindowMilliseconds) {
        return { action: 'showNotice', notice: 'couldNotSignIn' };
    }
    return { action: 'redeem', path: event.wantedPath };
}

export function markRedeemed(state: TabSignInState, now: number): TabSignInState {
    return { ...state, lastRedeemAt: now };
}

/** A page the tab starts loading on the installation: the login page and the redeem request do not count as a page the person wanted. */
export function observeStart(state: TabSignInState, url: string, installationUrl: string): TabSignInState {
    const parsed = parseOnOrigin(url, installationUrl);
    if (parsed === null || isLoginPath(parsed.pathname) || parsed.pathname === '/desktop/session') {
        return state;
    }
    return { ...state, wantedPath: `${parsed.pathname}${parsed.search}` };
}

/** What a committed or redirected navigation means; other origins mean nothing. */
export function eventForNavigation(state: TabSignInState, url: string, installationUrl: string): SignInEvent | null {
    const parsed = parseOnOrigin(url, installationUrl);
    if (parsed === null) {
        return null;
    }
    return isLoginPath(parsed.pathname) ? { kind: 'landedOnLogin', wantedPath: state.wantedPath } : { kind: 'landedElsewhere' };
}

export function noticeForError(error: QuickError): Notice {
    switch (error) {
        case 'signedOut':
            return 'signedOut';
        case 'quickUnavailable':
            return 'quickUnavailable';
        case 'tooOld':
            return 'tooOld';
        default:
            return 'couldNotSignIn';
    }
}

/** The POST that redeems a code: the code travels in the body only, never in the URL. */
export function redeemRequest(redeemUrl: string, code: string): { url: string; body: string; headers: string } {
    return {
        url: redeemUrl,
        body: new URLSearchParams({ code }).toString(),
        headers: 'Content-Type: application/x-www-form-urlencoded',
    };
}

function isLoginPath(pathname: string): boolean {
    return pathname === '/login' || pathname === '/login/';
}

function parseOnOrigin(url: string, installationUrl: string): URL | null {
    try {
        const parsed = new URL(url);
        return parsed.origin === new URL(installationUrl).origin ? parsed : null;
    } catch {
        return null;
    }
}

/** The page a tab shows while Yak Quick starts: none once it runs. */
export function quickStartNotice(status: 'pending' | 'running' | 'unavailable'): 'startingQuick' | 'quickDidNotStart' | null {
    if (status === 'pending') {
        return 'startingQuick';
    }
    return status === 'unavailable' ? 'quickDidNotStart' : null;
}

export type NoticePage = Exclude<Notice, 'quickUnavailable'> | 'startingQuick' | 'quickDidNotStart';

/** Yak Quick answering "unavailable" mid-session reads the same as it failing to start. */
export function pageForNotice(notice: Notice): NoticePage {
    return notice === 'quickUnavailable' ? 'quickDidNotStart' : notice;
}
