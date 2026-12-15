/** True when url shares the app's origin; malformed URLs and opaque ("null") origins never match. */
export function isSameOrigin(url: string, appUrl: string): boolean {
    try {
        const origin = new URL(url).origin;
        return origin !== 'null' && origin === new URL(appUrl).origin;
    } catch {
        return false;
    }
}

/** Only web and mail links may leave the shell for the system handler. */
export function isSafeExternalUrl(url: string): boolean {
    try {
        return ['http:', 'https:', 'mailto:'].includes(new URL(url).protocol);
    } catch {
        return false;
    }
}

import { decideLink } from './links/linkRules';

const ALLOWED_PERMISSIONS = new Set(['clipboard-sanitized-write', 'notifications']);

/** Deny by default; two permissions for the app origin only, and fullscreen also for the installation's preview hosts. */
export function isPermissionAllowed(permission: string, requestingUrl: string, appUrl: string, previewHostSuffix: string | null = null): boolean {
    if (permission === 'fullscreen') {
        return decideLink(requestingUrl, { origin: appUrl, previewHostSuffix }) !== 'external';
    }
    return ALLOWED_PERMISSIONS.has(permission) && isSameOrigin(requestingUrl, appUrl);
}
