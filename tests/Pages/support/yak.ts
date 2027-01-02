import { existsSync, readFileSync } from 'node:fs';
import { extname, join } from 'node:path';
import { expect, test as base, type BrowserContext, type Page, type Route } from 'playwright/test';
import type { SharedProps } from '@/types/shared';
import type { ThreadPageData } from '@/types/threads';
import { LiveHub } from './live.ts';

const root = join(import.meta.dirname, '../../..');
const types: Record<string, string> = {
    '.css': 'text/css', '.html': 'text/html', '.js': 'text/javascript', '.json': 'application/json', '.png': 'image/png', '.svg': 'image/svg+xml',
    '.mp4': 'video/mp4', '.webm': 'video/webm',
    '.webmanifest': 'application/json', '.webp': 'image/webp', '.woff': 'font/woff', '.woff2': 'font/woff2',
};
const origin = 'http://yak.test';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
export type Json = any;
export type SavedPage = { component: string; url: string; savedAt: string; props: Json; answers?: Record<string, Json>; [key: string]: Json };
/** The props of a saved page: typed for a thread, so that a change which the app no longer knows fails the type check. */
export type PropsOf<Name extends string> = Name extends `thread/${string}` ? SharedProps & ThreadPageData : SharedProps & Json;
export type SentRequest = { method: string; path: string; query: Record<string, string>; body: Json };
type Answer = { status?: number; json?: Json; body?: string | Buffer; headers?: Record<string, string>; contentType?: string };
type Answering = Answer | ((sent: SentRequest, headers: Record<string, string>) => Answer | void | Promise<Answer | void>);

const publicFiles = new Map<string, Buffer | null>();

function publicFile(path: string): Buffer | null {
    if (!publicFiles.has(path)) {
        const file = join(root, 'public', path);
        publicFiles.set(path, extname(path) !== '' && existsSync(file) ? readFileSync(file) : null);
    }

    return publicFiles.get(path) ?? null;
}

function document(saved: SavedPage): string {
    const manifest = JSON.parse(String(publicFile('build/manifest.json') ?? '{}')) as Record<string, { file: string; css?: string[] }>;
    const script = manifest['resources/js/app.tsx'];

    if (script === undefined) {
        throw new Error('Page tests use the built bundle. Run `npm run build:test` first.');
    }

    const styles = [manifest['resources/css/app.css']?.file, ...(script.css ?? [])].filter(Boolean).map((file) => `<link rel="stylesheet" href="/build/${file}">`).join('');
    // The server never sends this optional prop with a whole page.
    const json = JSON.stringify({ ...saved, props: { ...saved.props, newThread: undefined } }).replaceAll('<', '\\u003c');

    return `<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Yak</title><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">`
        + `<meta name="yak-embed-log" content="1">${styles}<script type="module" src="/build/${script.file}"></script></head>`
        + `<body><script data-page="app" type="application/json">${json}</script><div id="app"></div></body></html>`;
}

/** The props that a browser keeps between pages: the server marks them on every page, and a saved page leaves the mark out. */
const onceProps = { threadList: { prop: 'threadList', expiresAt: null }, nav: { prop: 'nav', expiresAt: null } };

/** A page that tests/Feature/Pages saved from the real server. Every call gives a fresh copy. */
export function savedPage(name: string): SavedPage {
    return { ...JSON.parse(readFileSync(join(root, 'tests/Fixtures/pages', `${name}.json`), 'utf8')), onceProps: structuredClone(onceProps) } as SavedPage;
}

/** Who looks at the page. Give it as the change of `open`: `yak.open('thread/team', as(priya))`. */
export const as = (person: { id: number; name: string; initials: string }) => (props: { auth: SharedProps['auth'] }): void => {
    props.auth.user = { email: `${person.id}@example.com`, isAdmin: false, ...props.auth.user, ...person };
};
export const jane = { id: 1, name: 'Jane Cooper', initials: 'JC' };
export const priya = { id: 2, name: 'Priya Shah', initials: 'PS' };

/**
 * The server as this one browser sees it: it answers page visits with the saved pages, records what the page sends, and
 * holds the live connection.
 */
export class Yak {
    readonly sent: SentRequest[] = [];
    /** Set by a test whose page throws on purpose: errors that match do not fail it. */
    expectedErrors: RegExp | null = null;
    private readonly pages = new Map<string, SavedPage>();
    private readonly customAnswers: Array<{ method: string; path: RegExp; answer: Answering }> = [];
    private current: SavedPage | null = null;
    private changes = 0;

    constructor(readonly page: Page, readonly live: LiveHub) {}

    /** Opens a saved page. `change` edits the server's data first; `at` picks another address, such as one with a `?panel=`; `changePage` edits the page object itself, for `deferredProps`. */
    async open<Name extends string>(name: Name, change?: (props: PropsOf<Name>) => void, at?: string, changePage?: (page: SavedPage) => void): Promise<SavedPage> {
        const saved = this.serve(name, change);
        changePage?.(saved);
        const url = at ?? saved.url;
        await this.page.clock.install({ time: saved.savedAt });
        await this.page.goto(url);
        // The app has drawn its first page when the mount point has content.
        await this.page.locator('#app > *').first().waitFor({ state: 'attached' });

        return saved;
    }

    /** Makes a saved page available at its address, for a visit that the page itself starts. */
    serve<Name extends string>(name: Name, change?: (props: PropsOf<Name>) => void): SavedPage {
        const saved = savedPage(name);
        change?.(saved.props);
        this.pages.set(new URL(saved.url, origin).pathname, saved);
        this.current ??= saved;

        return saved;
    }

    /** The server's data of the open page. A change reaches the browser with its next reload of the props. */
    get props(): Json {
        return this.pages.get(new URL(this.page.url()).pathname)?.props ?? this.current?.props;
    }

    /** The JSON that the open page fetches beside its props, by address: `yak.answers['/threads/thread01/diff']`. */
    get answers(): Record<string, Json> {
        return this.current?.answers ?? {};
    }

    /** The server adds an event to the thread and tells every open browser. The next fetch of the events has it too. */
    append(type: string, data: Json): void {
        const thread = this.props.thread.id as string;
        const feed = this.answers[`/threads/${thread}/events`];
        const event = { sequence: feed.latestSequence + 1, type, data, createdAt: new Date(Date.parse(this.current?.savedAt ?? '') + 1000).toISOString() };
        feed.events.push(event);
        feed.latestSequence = event.sequence;
        this.live.send(`private-thread.${thread}`, 'thread.event', event);
    }

    /** The server tells every open browser that the thread's data changed, as it does after it saves a shared file. The page then reads its props again. */
    async announceChange(): Promise<void> {
        const { status, sandboxState, runnerState } = this.props.thread;
        this.append('thread', { status, sandboxState, runnerState, blockedReason: null, showKey: `change-${++this.changes}` });
        // The page waits a moment, so that several events cause one read.
        await this.page.clock.runFor(1_000);
    }

    /**
     * What the server answers to a request, in place of the default. A later call wins. `path` is a path (`*` stands for
     * one part), a pattern, or the full address of another site, such as a running app. An answering function may change
     * `yak.props` and return nothing: the page then gets its props as they are now, as after a redirect.
     */
    answer(method: string, path: string | RegExp, answer: Answering): void {
        const pattern = typeof path === 'string' ? new RegExp(`^${path.replaceAll(/[.?+^$()[\]\\{}|]/g, '\\$&').replaceAll('*', '[^/]+')}$`) : path;
        this.customAnswers.unshift({ method: method.toUpperCase(), path: pattern, answer });
    }

    sentTo(method: string, path: string | RegExp): SentRequest[] {
        return this.sent.filter((sent) => sent.method === method.toUpperCase() && (typeof path === 'string' ? sent.path === path : path.test(sent.path)));
    }

    /** Waits until the page has sent this request, and gives the last one. */
    async waitForSent(method: string, path: string | RegExp, count = 1): Promise<SentRequest> {
        await expect.poll(() => this.sentTo(method, path).length, { message: `${method} ${path} was not sent ${count} time(s).` }).toBeGreaterThanOrEqual(count);

        return this.sentTo(method, path).at(-1) as SentRequest;
    }

    /** @internal */
    async handle(route: Route): Promise<void> {
        const request = route.request();
        const url = new URL(request.url());
        const address = url.origin === origin ? url.pathname : url.origin + url.pathname;
        const file = url.origin === origin ? publicFile(url.pathname) : null;

        if (file !== null) {
            return route.fulfill({ body: file, contentType: types[extname(url.pathname)] ?? 'application/octet-stream' });
        }

        const headers = request.headers();
        const method = request.method() === 'POST' && headers['x-http-method-override'] ? headers['x-http-method-override'].toUpperCase() : request.method();
        const sent: SentRequest = { method, path: address, query: Object.fromEntries(url.searchParams), body: bodyOf(request.postData(), headers['content-type']) };
        this.sent.push(sent);

        const custom = this.customAnswers.find((candidate) => candidate.method === method && candidate.path.test(address));
        const answer = custom === undefined ? undefined : typeof custom.answer === 'function' ? await custom.answer(sent, headers) : custom.answer;

        if (answer !== undefined) {
            return route.fulfill({ status: answer.status ?? 200, headers: answer.headers, contentType: answer.contentType, ...(answer.json === undefined ? { body: answer.body ?? '' } : { json: answer.json }) });
        }

        // The page asks the font service for its fonts; no font is not an error.
        if (/^https:\/\/fonts\.(googleapis|gstatic)\.com$/.test(url.origin)) {
            return route.fulfill({ body: '', contentType: 'text/css' });
        }

        // Pictures of people without a Yak account come from GitHub.
        if (url.origin === 'https://github.com' && url.pathname.endsWith('.png')) {
            return route.fulfill({ body: '<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"/>', contentType: 'image/svg+xml' });
        }

        if (url.origin !== origin) {
            return route.abort();
        }

        if (url.pathname === '/broadcasting/auth') {
            return route.fulfill({ json: this.live.authorize(String(sent.body?.channel_name), this.props) });
        }

        // The new-thread dialog reads its data on every page. A saved page has it only when the test adds it.
        if (method === 'GET' && url.pathname === '/threads/new/form' && this.props?.newThread !== undefined) {
            return route.fulfill({ json: this.props.newThread });
        }

        const isInertia = headers['x-inertia'] === 'true';
        // What the page asks for with another method when it opens, saved as `POST /address`.
        const changed = this.answers[`${method} ${url.pathname}`];

        if (changed !== undefined) {
            return route.fulfill({ json: changed });
        }

        // A saved form: the server redirects back, and the browser gets the page as it is now.
        if (method !== 'GET' && isInertia) {
            return this.answerPage(route, this.pages.get(new URL(this.page.url()).pathname) ?? (this.current as SavedPage), headers);
        }

        const saved = this.pages.get(url.pathname);
        const json = this.answers[url.pathname];

        if (method === 'GET' && json !== undefined) {
            const after = url.searchParams.get('after');

            return route.fulfill({ json: after === null ? json : { ...json, events: json.events.filter((event: Json) => event.sequence > Number(after)) } });
        }

        if (method === 'GET' && saved !== undefined) {
            return isInertia ? this.answerPage(route, { ...saved, url: url.pathname + url.search }, headers) : route.fulfill({ contentType: 'text/html', body: document({ ...saved, url: url.pathname + url.search }) });
        }

        return method === 'GET' ? route.fulfill({ status: 404, json: { message: `No saved answer for ${url.pathname}` } }) : route.fulfill({ json: {} });
    }

    private async answerPage(route: Route, saved: SavedPage, headers: Record<string, string>): Promise<void> {
        const only = headers['x-inertia-partial-component'] === saved.component ? headers['x-inertia-partial-data']?.split(',') : undefined;
        const except = headers['x-inertia-partial-component'] === saved.component ? headers['x-inertia-partial-except']?.split(',') : undefined;
        const props = Object.fromEntries(Object.entries(saved.props).filter(([key]) => key === 'errors' || ((only?.includes(key) ?? key !== 'newThread') && !except?.includes(key))));

        // As the server does: a poll puts page 1 before the rows on the page, and a list that is reset replaces them.
        const reset = headers['x-inertia-reset']?.split(',') ?? [];
        const merged = ((saved.mergeProps ?? []) as string[]).filter((path) => !reset.includes(path.split('.')[0]));
        const isPrepended = headers['x-inertia-infinite-scroll-merge-intent'] === 'prepend';
        const scrollProps = Object.fromEntries(Object.entries((saved.scrollProps ?? {}) as Record<string, object>).map(([key, scroll]) => [key, { ...scroll, reset: reset.includes(key) }]));

        return route.fulfill({
            json: { ...saved, props, ...(saved.mergeProps && { mergeProps: isPrepended ? [] : merged, prependProps: isPrepended ? merged : [] }), ...(saved.scrollProps && { scrollProps }) },
            headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' },
        });
    }
}

function bodyOf(data: string | null, contentType: string | undefined): Json {
    if (data === null || data === '') {
        return null;
    }

    if (contentType?.includes('json')) {
        return JSON.parse(data);
    }

    if (contentType?.includes('urlencoded')) {
        return Object.fromEntries(new URLSearchParams(data));
    }

    return data;
}

/** The fake address is plain http, where the browser has no `randomUUID`. People open Yak over https. */
async function provideRandomUuid(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const hex = (digits: number) => Array.from(crypto.getRandomValues(new Uint8Array(digits)), (byte) => (byte % 16).toString(16)).join('');
        crypto.randomUUID ??= () => `${hex(8)}-${hex(4)}-4${hex(3)}-8${hex(3)}-${hex(12)}`;
    });
}

/** Opens one more browser on the same server data and the same live connection, for a second person. */
export async function connect(context: BrowserContext, live: LiveHub): Promise<Yak> {
    const page = await context.newPage();
    const yak = new Yak(page, live);
    await provideRandomUuid(page);
    await page.route('**/*', (route) => yak.handle(route));
    await live.attach(page);

    return yak;
}

export const test = base.extend<{ live: LiveHub; yak: Yak; join: () => Promise<Yak> }>({
    live: async ({}, use) => use(new LiveHub()),
    yak: async ({ page, live }, use) => {
        const yak = new Yak(page, live);
        const errors: Error[] = [];
        // WebKit reports a request that a new page cut off as an error of the old page.
        page.on('pageerror', (error) => /due to access control checks/.test(error.message) || yak.expectedErrors?.test(error.message) || errors.push(error));
        await provideRandomUuid(page);
        await page.route('**/*', (route) => yak.handle(route));
        await live.attach(page);
        await use(yak);
        expect(errors, 'The page threw an error.').toEqual([]);
    },
    /** A second person's browser in the same thread. */
    join: async ({ browser, live, contextOptions }, use) => {
        const contexts: BrowserContext[] = [];
        await use(async () => {
            const context = await browser.newContext({ ...contextOptions, baseURL: origin, serviceWorkers: 'block' });
            contexts.push(context);

            return connect(context, live);
        });
        await Promise.all(contexts.map((context) => context.close()));
    },
});

export { expect };
