/** True when url shares the app's origin; malformed URLs never match. */
export function isSameOrigin(url: string, appUrl: string): boolean {
    try {
        return new URL(url).origin === new URL(appUrl).origin;
    } catch {
        return false;
    }
}
