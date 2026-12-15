import type { QuickError } from '../quick/QuickLink';

export type Notice = 'couldNotSignIn' | 'signedOut' | 'quickUnavailable' | 'tooOld';

export type TabSignInState = {
    /** Path and query of the last page the tab asked for that was not the login page. */
    wantedPath: string;
    /** When the tab last asked for a code, so a login that follows a redeem is not redeemed again. */
    lastRedeemAt: number | null;
};

export type SignInEvent = { kind: 'landedOnLogin'; wantedPath: string } | { kind: 'landedElsewhere' } | { kind: 'redeemFailed' };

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
    if (event.kind === 'redeemFailed') {
        return { action: 'showNotice', notice: 'couldNotSignIn' };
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
    if (parsed === null || isLoginPath(parsed.pathname) || parsed.pathname === redeemPath) {
        return state;
    }
    return { ...state, wantedPath: safeWantedPath(`${parsed.pathname}${parsed.search}`, installationUrl) };
}

/** What a committed or redirected navigation means; other origins mean nothing. */
export function eventForNavigation(state: TabSignInState, url: string, installationUrl: string): SignInEvent | null {
    const parsed = parseOnOrigin(url, installationUrl);
    if (parsed === null) {
        return null;
    }
    if (parsed.pathname === redeemPath) {
        // A successful redeem answers 303 to the wanted page, so a committed redeem page is a refusal.
        return { kind: 'redeemFailed' };
    }
    return isLoginPath(parsed.pathname)
        ? { kind: 'landedOnLogin', wantedPath: safeWantedPath(state.wantedPath, installationUrl) }
        : { kind: 'landedElsewhere' };
}

/** The URL a tab records for itself: a refused redeem page never becomes the tab's address, so a reload cannot post a spent code. */
export function tabUrlFor(url: string, state: TabSignInState, installationUrl: string): string {
    const parsed = parseOnOrigin(url, installationUrl);
    if (parsed === null || parsed.pathname !== redeemPath) {
        return url;
    }
    return new URL(safeWantedPath(state.wantedPath, installationUrl), installationUrl).toString();
}

const maximumPathLength = 2048;

/** A path on the installation's own origin, else `/`: a wanted path comes from page URLs and is never trusted as an address. */
export function safeWantedPath(candidate: string, installationUrl: string): string {
    if (
        candidate.length > maximumPathLength ||
        !candidate.startsWith('/') ||
        candidate.startsWith('//') ||
        // eslint-disable-next-line no-control-regex
        /[\\\u0000-\u001f\u007f]/.test(candidate)
    ) {
        return '/';
    }
    try {
        const resolved = new URL(candidate, installationUrl);
        return resolved.origin === new URL(installationUrl).origin ? `${resolved.pathname}${resolved.search}` : '/';
    } catch {
        return '/';
    }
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

const redeemPath = '/desktop/session';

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

export type NoticePage = Exclude<Notice, 'quickUnavailable'> | 'startingQuick' | 'quickDidNotStart' | 'doesNotAnswer';

/** Yak Quick answering "unavailable" mid-session reads the same as it failing to start. */
export function pageForNotice(notice: Notice): NoticePage {
    return notice === 'quickUnavailable' ? 'quickDidNotStart' : notice;
}

type NoticeEntry = { tabId: number; installationId: string | null; page: NoticePage };

/** The tabs whose notice is one of these pages, optionally only those of one installation. */
export function tabsShowing(entries: NoticeEntry[], pages: NoticePage[], installationId?: string): number[] {
    return entries
        .filter((entry) => pages.includes(entry.page) && (installationId === undefined || entry.installationId === installationId))
        .map((entry) => entry.tabId);
}

type Flight = { ownerTabId: number; startedAt: number; waitingTabIds: number[] };

/**
 * One redeem in flight per installation: a second redeem in the same partition would sign the first one out,
 * so tabs that land on the login page meanwhile wait for its outcome.
 */
export class RedeemQueue {
    private readonly flights = new Map<string, Flight>();

    request(installationId: string, tabId: number, now: number): 'start' | 'wait' {
        const flight = this.flights.get(installationId);
        if (flight !== undefined && now - flight.startedAt < redeemWindowMilliseconds) {
            if (flight.ownerTabId !== tabId && !flight.waitingTabIds.includes(tabId)) {
                flight.waitingTabIds.push(tabId);
            }
            return 'wait';
        }
        this.flights.set(installationId, { ownerTabId: tabId, startedAt: now, waitingTabIds: [] });
        return 'start';
    }

    /** Ends the flight when the tab owns it; the tabs that waited learn the outcome. Any other tab changes nothing. */
    finish(installationId: string, tabId: number): number[] | null {
        const flight = this.flights.get(installationId);
        if (flight === undefined || flight.ownerTabId !== tabId) {
            return null;
        }
        this.flights.delete(installationId);
        return flight.waitingTabIds;
    }

    /** A closed tab leaves the queue; one that owned a flight ends it as a failure. */
    drop(tabId: number): { installationId: string; waitingTabIds: number[] } | null {
        for (const [installationId, flight] of this.flights) {
            if (flight.ownerTabId === tabId) {
                this.flights.delete(installationId);
                return { installationId, waitingTabIds: flight.waitingTabIds };
            }
            flight.waitingTabIds = flight.waitingTabIds.filter((waiting) => waiting !== tabId);
        }
        return null;
    }
}
