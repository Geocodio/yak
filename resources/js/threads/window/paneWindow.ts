/** The iPad and visionOS app names the page of a pane's window, so it also knows its pane after a redirect or a new load. */
const PANE_WINDOW_NAME = /^yak-pane:([a-z]{1,20})$/;

export function paneOfWindowName(name: string): string | null {
    return PANE_WINDOW_NAME.exec(name)?.[1] ?? null;
}

/** The pane that this window shows alone, such as `preview` or `overview`; null in every other window. */
export function ownPane(): string | null {
    return typeof window === 'undefined' ? null : paneOfWindowName(window.name);
}

/** The path to open in the main window when `href` leaves the page at `current`; null for a place on that page or another site. */
export function pathThatLeaves(href: string, current: string): string | null {
    const url = new URL(href, current);
    const here = new URL(current);

    return url.origin !== here.origin || url.pathname === here.pathname ? null : `${url.pathname}${url.search}${url.hash}`;
}
