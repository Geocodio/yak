export type LinkDecision = 'tab' | 'previewTab' | 'external';

export type LinkInstallation = { origin: string; previewHostSuffix: string | null };

/**
 * Where a link clicked inside an installation's tab goes: the installation's own origin stays a tab (with the
 * installation's partition), a host below its preview suffix opens a preview tab (own partition), everything else
 * leaves for the system. Only http and https can be tabs; anything malformed is external.
 */
export function decideLink(url: string, installation: LinkInstallation): LinkDecision {
    let target: URL;
    let own: URL;
    try {
        target = new URL(url);
        own = new URL(installation.origin);
    } catch {
        return 'external';
    }
    if (target.protocol !== 'http:' && target.protocol !== 'https:') {
        return 'external';
    }
    if (target.origin === own.origin) {
        return 'tab';
    }
    const suffix = installation.previewHostSuffix?.trim().replace(/^\.+/, '').toLowerCase() ?? '';
    if (suffix !== '' && target.protocol === own.protocol && target.hostname.toLowerCase().endsWith(`.${suffix}`)) {
        return 'previewTab';
    }
    return 'external';
}

/** The installation's session lives here; its tabs and its preview tabs use it, with no preload. */
export function installationPartition(installationId: string): string {
    return `persist:installation-${installationId}`;
}

export type TabKind = 'installation' | 'preview';
export type LinkTrigger = 'redirect' | 'click' | 'open';
export type LinkRoute = 'stay' | 'tab' | 'previewTab' | 'external';

/**
 * What a tab does with an address it is about to show. A redirect between the installation and one of its preview hosts
 * stays in the tab (the sign-in bounce goes there and back); a click or a window.open opens the right kind of tab. A preview
 * is branch code, so its window.open only ever opens another preview of the installation; the rest goes to the browser.
 */
export function routeLink(kind: TabKind, trigger: LinkTrigger, url: string, installation: LinkInstallation): LinkRoute {
    const decision = decideLink(url, installation);
    if (decision === 'external') {
        return 'external';
    }
    if (kind === 'installation') {
        if (decision === 'tab') return trigger === 'open' ? 'tab' : 'stay';
        return trigger === 'redirect' ? 'stay' : 'previewTab';
    }
    if (decision === 'previewTab') return trigger === 'open' ? 'previewTab' : 'stay';
    if (trigger === 'redirect') return 'stay';
    return trigger === 'click' ? 'tab' : 'external';
}

/**
 * Whether a subframe of a tab may load an address. A subframe never gets the bridge (the preload exposes it to the
 * main frame of the installation's origin only), so any web page may load in one, whether or not Quick has told the shell
 * the installation's preview host suffix yet. Other schemes stay blocked.
 */
export function allowsSubframeNavigation(url: string): boolean {
    if (url.startsWith('about:')) return true;
    try {
        const { protocol } = new URL(url);
        return protocol === 'http:' || protocol === 'https:';
    } catch {
        return false;
    }
}
