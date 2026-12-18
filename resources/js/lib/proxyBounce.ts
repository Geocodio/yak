/**
 * A Yak preview proxy checks access with Yak's own `/internal/…` endpoints. An older Yak answers an Inertia visit
 * there with "reload at /internal/…", which would send the visitor to an endpoint that refuses browsers. Such a reload
 * becomes a full load of the page the person asked for; for a background reload (no page asked for) it is skipped, so
 * a poll never reloads the page. Any other reload is left alone.
 */
export function pageAfterProxyBounce(target: URL, requested: URL | null, current: URL): URL | 'skip' | 'leave' {
    if (target.origin !== current.origin || !target.pathname.startsWith('/internal/')) {
        return 'leave';
    }

    return requested ?? 'skip';
}
