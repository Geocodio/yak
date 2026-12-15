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

const ALLOWED_PERMISSIONS = new Set(['clipboard-sanitized-write', 'notifications', 'fullscreen']);

/** Deny by default; three permissions, same-origin requesters only. A preview runs branch code, so it never gets fullscreen. */
export function isPermissionAllowed(permission: string, requestingUrl: string, appUrl: string): boolean {
    return ALLOWED_PERMISSIONS.has(permission) && isSameOrigin(requestingUrl, appUrl);
}
