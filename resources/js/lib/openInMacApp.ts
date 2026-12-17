/** What a browser said about opening links to Yak in the Mac app; remembered per browser, never per account. */
export type MacAppChoice = 'app' | 'browser' | null;

/** What a page opened in a browser does: hand itself to the Mac app, ask once, or nothing. */
export type MacAppOffer = 'open' | 'ask' | 'none';

export const MAC_APP_CHOICE_KEY = 'yak:open-in-mac-app';
/** Set in one browser tab after "Continue in browser", so that tab stays even on a reload. */
export const STAY_IN_TAB_KEY = 'yak:open-in-mac-app:stay';

type Storage = { getItem(key: string): string | null; setItem(key: string, value: string): void; removeItem(key: string): void };

export type MacAppOfferInput = {
    /** The server's word that the person has a Mac app signed in recently; only on a full page load. */
    hasMacApp: boolean;
    userAgent: string;
    /** `reload` and `back_forward` mean the person is already working in this tab. */
    navigationType: string | null;
    choice: MacAppChoice;
    isStayingInTab: boolean;
};

/** Only a browser on a Mac of a person with the app, arriving at a page, gets the offer; the app's own window never does. */
export function decideMacAppOffer(input: MacAppOfferInput): MacAppOffer {
    if (!input.hasMacApp || input.isStayingInTab || input.choice === 'browser') {
        return 'none';
    }

    if (!isMacBrowser(input.userAgent)) {
        return 'none';
    }

    if (input.navigationType === 'reload' || input.navigationType === 'back_forward') {
        return 'none';
    }

    return input.choice === 'app' ? 'open' : 'ask';
}

/** A browser on a Mac; the Mac app's own window and the phone app's web view are not browsers here. */
export function isMacBrowser(userAgent: string): boolean {
    return /Macintosh/.test(userAgent) && !/YakDesktop\/|YakApp\//.test(userAgent);
}

/** The browser's local or session storage; null where the browser refuses it. */
export function browserStorage(kind: 'localStorage' | 'sessionStorage'): Storage | null {
    try {
        return window[kind];
    } catch {
        return null;
    }
}

/** The address that makes the Mac app open this page; the app opens it only on an installation it is signed in to. */
export function macAppAddress(pageUrl: string): string {
    return `yak-desktop://open?url=${encodeURIComponent(pageUrl)}`;
}

export function readMacAppChoice(storage: Storage | null): MacAppChoice {
    try {
        const value = storage?.getItem(MAC_APP_CHOICE_KEY) ?? null;

        return value === 'app' || value === 'browser' ? value : null;
    } catch {
        return null;
    }
}

/** Saves the choice; null forgets it, so the next page that arrives asks again. */
export function saveMacAppChoice(storage: Storage | null, choice: MacAppChoice): void {
    try {
        if (choice === null) {
            storage?.removeItem(MAC_APP_CHOICE_KEY);
        } else {
            storage?.setItem(MAC_APP_CHOICE_KEY, choice);
        }
    } catch {
        // A browser that refuses storage asks again next time.
    }
}

export function isStayingInTab(storage: Storage | null): boolean {
    try {
        return storage?.getItem(STAY_IN_TAB_KEY) === '1';
    } catch {
        return false;
    }
}

export function stayInTab(storage: Storage | null): void {
    try {
        storage?.setItem(STAY_IN_TAB_KEY, '1');
    } catch {
        // Nothing to remember it in; the overlay still goes away.
    }
}
