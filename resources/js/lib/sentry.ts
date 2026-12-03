import * as Sentry from '@sentry/react';

function metaContent(name: string): string | undefined {
    return document.querySelector<HTMLMetaElement>(`meta[name="yak-sentry-${name}"]`)?.content || undefined;
}

/** Drops the query string and fragment, which can carry thread or preview tokens. */
export function stripUrl(url: string): string {
    return url.replace(/[?#].*$/, '');
}

export function scrubEvent<T extends Sentry.ErrorEvent>(event: T): T {
    if (event.request?.url) {
        event.request.url = stripUrl(event.request.url);
    }
    delete event.request?.query_string;

    for (const breadcrumb of event.breadcrumbs ?? []) {
        const data = breadcrumb.data as Record<string, unknown> | undefined;

        for (const key of ['url', 'from', 'to']) {
            if (typeof data?.[key] === 'string') {
                data[key] = stripUrl(data[key]);
            }
        }
    }

    return event;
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
    });
}
