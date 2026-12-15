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

/** The installation's own session lives here; only its own tabs use it. */
export function installationPartition(installationId: string): string {
    return `persist:installation-${installationId}`;
}

/** Previews of an installation share one partition of their own, apart from the installation's session. */
export function previewPartition(installationId: string): string {
    return `persist:preview-${installationId}`;
}
