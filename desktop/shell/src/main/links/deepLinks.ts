export type DeepLink = { installation: string; path: string };

const maximumLinkLength = 2048;
const maximumPathLength = 1500;
const installationPattern = /^[A-Za-z0-9-]{1,64}$/;
// eslint-disable-next-line no-control-regex
const controlCharacters = /[\u0000-\u001f\u007f-\u009f]/;

/** A plain path on the installation's own origin: one leading slash, no second slash, no backslash, no control characters. */
export function isPlainPath(path: string): boolean {
    return (
        path.length <= maximumPathLength &&
        path.startsWith('/') &&
        !path.startsWith('//') &&
        !path.includes('\\') &&
        !controlCharacters.test(path)
    );
}

/** Reads a `yak-desktop://open?installation=<id>&path=<path>` address; anything else is null. A missing path means `/`. */
export function parseDeepLink(url: string): DeepLink | null {
    if (url.length > maximumLinkLength) {
        return null;
    }
    let parsed: URL;
    try {
        parsed = new URL(url);
    } catch {
        return null;
    }
    if (parsed.protocol !== 'yak-desktop:' || parsed.hostname !== 'open') {
        return null;
    }
    const installation = parsed.searchParams.get('installation');
    if (installation === null || !installationPattern.test(installation)) {
        return null;
    }
    const path = parsed.searchParams.get('path') ?? '/';
    return isPlainPath(path) ? { installation, path } : null;
}

/** The address a link opens on its installation; a path that would leave the installation's origin opens `/`. */
export function deepLinkTarget(link: DeepLink, installationUrl: string): string {
    const base = new URL(installationUrl);
    const target = new URL(link.path, base);
    return target.origin === base.origin ? target.toString() : new URL('/', base).toString();
}

/** The open tab of this installation that shows the target's path and query, whatever its fragment; preview tabs never match. */
export function findTabForTarget<Tab extends { id: number; url: string; installationId: string | null; preview: boolean }>(
    tabs: Tab[],
    installationId: string,
    target: string,
): Tab | undefined {
    const wanted = new URL(target);
    const withoutTrailingSlash = (pathname: string): string => (pathname.length > 1 ? pathname.replace(/\/+$/, '') : pathname);
    return tabs.find((tab) => {
        if (tab.installationId !== installationId || tab.preview) return false;
        try {
            const open = new URL(tab.url);
            return withoutTrailingSlash(open.pathname) === withoutTrailingSlash(wanted.pathname) && open.search === wanted.search;
        } catch {
            return false;
        }
    });
}

/** A script that moves a page to a fragment; the same fragment fires `hashchange` by hand so the page scrolls again without a reload. */
export function fragmentScript(fragment: string): string {
    const literal = JSON.stringify(fragment);
    return `(() => { const fragment = ${literal}; if (window.location.hash === '#' + fragment) { window.dispatchEvent(new HashChangeEvent('hashchange')); } else { window.location.hash = fragment; } })()`;
}

/** How an open tab reaches a link's fragment: a tab without a page yet takes it in its address, a live page is told, no fragment needs nothing. */
export function decideFragmentMove(hasView: boolean, fragment: string): 'address' | 'script' | 'none' {
    if (!hasView) return 'address';
    return fragment === '' ? 'none' : 'script';
}
