import * as Sentry from '@sentry/react';

function metaContent(name: string): string | undefined {
    return document.querySelector<HTMLMetaElement>(`meta[name="yak-sentry-${name}"]`)?.content || undefined;
}

// A URL or path in running text: absolute http(s) URLs, or a path starting with a slash.
const urlPattern = /(?:https?:\/\/[^\s"'<>)]+|(?<![\w/])\/[\w\-./%~]*[^\s"'<>)]*)/g;

// Paths that carry a secret in a segment: public artifact tokens and shared file ids.
const secretPathPattern = /(\/(?:artifacts\/public|files)\/)[^/?#\s"']+/g;

// Any long opaque segment (tokens, signatures, ids) is replaced too.
const opaqueSegmentPattern = /\/(?=[A-Za-z0-9_-]*\d)[A-Za-z0-9_-]{24,}(?=[/?#\s"']|$)/g;

/** Drops query strings and fragments and redacts secret path segments in every URL or path inside a string. */
export function redactUrls(text: string): string {
    return text.replace(urlPattern, (match) =>
        match
            .replace(/[?#].*$/, '')
            .replace(secretPathPattern, '$1[token]')
            .replace(opaqueSegmentPattern, '/[token]'),
    );
}

function redactValue(value: unknown): unknown {
    if (typeof value === 'string') {
        return redactUrls(value);
    }

    if (Array.isArray(value)) {
        return value.map(redactValue);
    }

    if (value && typeof value === 'object') {
        return Object.fromEntries(Object.entries(value).map(([key, inner]) => [key, redactValue(inner)]));
    }

    return value;
}

export function scrubBreadcrumb<T extends Sentry.Breadcrumb>(breadcrumb: T): T {
    if (breadcrumb.message) {
        breadcrumb.message = redactUrls(breadcrumb.message);
    }

    if (breadcrumb.data) {
        breadcrumb.data = redactValue(breadcrumb.data) as typeof breadcrumb.data;
    }

    return breadcrumb;
}

export function scrubEvent<T extends Sentry.ErrorEvent>(event: T): T {
    if (event.request) {
        // An allowlist: headers (Referer, Cookie), cookies, query string and body never leave the browser.
        const { url, method } = event.request;

        event.request = { ...(url ? { url: redactUrls(url) } : {}), ...(method ? { method } : {}) };
    }

    if (event.message) {
        event.message = redactUrls(event.message);
    }

    for (const exception of event.exception?.values ?? []) {
        if (exception.value) {
            exception.value = redactUrls(exception.value);
        }
    }

    event.breadcrumbs = event.breadcrumbs?.map(scrubBreadcrumb);

    return event;
}

/** Names the look of the page on every report, so a page that only one theme breaks can be found. */
export function reportLook({ theme, font, mode }: { theme: string; font: string; mode: string }, onTrial: boolean): void {
    Sentry.setTag('theme', theme);
    Sentry.setContext('look', { theme, font, mode, onTrial });
}

/** Starts browser error reporting only when the page carries a DSN. */
export function initSentry(): void {
    const dsn = metaContent('dsn');

    if (!dsn) {
        return;
    }

    Sentry.init({
        dsn,
        environment: metaContent('environment'),
        release: metaContent('release'),
        tracesSampleRate: 0,
        beforeSend: scrubEvent,
        beforeBreadcrumb: scrubBreadcrumb,
    });
}
