import { expect, test } from './support/yak.ts';
import { appHtml, answerNoteStore, appOrigin, previewTab, serveFrames } from './files/helpers.ts';

const apiOrigin = 'https://t-acmeapp01--api.yak.example.com';
type App = { name: string; url: string | null; path: string; isDefault: boolean; hasApi: boolean };
type Target = { threadId: string; title: string; kind: string; url: string | null; state: string; canRestore: boolean; apps: App[] };
type Props = { thread: { preview: { apps: App[]; state: string; targets: Target[] } }; appNotes?: unknown };

const web: App = { name: 'web', url: `${appOrigin}/`, path: '/', isDefault: true, hasApi: false };
const api: App = { name: 'api', url: `${apiOrigin}/`, path: '/v1', isDefault: false, hasApi: true };

/** The Preview tab with a plain running app, so that the frame is the bare preview frame. */
const withApps = (apps: App[], keepNotes = false) => (props: Props): void => {
    props.thread.preview.apps = apps;
    props.thread.preview.targets[0].apps = apps;
    props.thread.preview.state = 'ready';
    props.thread.preview.targets[0].state = 'ready';
    if (!keepNotes) {
        delete props.appNotes;
    }
};

test('shows no switcher while the preview has one app', async ({ yak, page }) => {
    await yak.open('thread/files/editor', withApps([web]), previewTab);

    await expect(page.getByTestId('preview-frame')).toBeVisible();
    await expect(page.getByTestId('preview-app-switcher')).toHaveCount(0);
});

test('shows Browser and API for an app with an API, and no view control for one without', async ({ yak, page }) => {
    await yak.open('thread/files/editor', withApps([web, api]), previewTab);

    await expect(page.getByTestId('preview-view-switch')).toHaveCount(0);

    await page.getByTestId('preview-app-api').click();
    await expect(page.getByTestId('preview-view-page')).toHaveText('Browser');
    await expect(page.getByTestId('preview-view-requests')).toHaveText('API');
    await expect(page.getByTestId('preview-toolbar')).not.toContainText("thread's sandbox");
});

test('leaves the API view when an app without an API is chosen', async ({ yak, page }) => {
    await yak.open('thread/files/editor', withApps([web, api]), previewTab);
    await page.getByTestId('preview-app-api').click();
    await page.getByTestId('preview-view-requests').click();
    await expect(page.getByTestId('api-requests-view')).toBeVisible();

    await page.getByTestId('preview-app-web').click();

    await expect(page.getByTestId('api-requests-view')).toHaveCount(0);
    await expect(page.getByTestId('preview-view-switch')).toHaveCount(0);
    await expect(page.getByTestId('preview-frame')).toHaveAttribute('src', `${appOrigin}/`);
});

test('lists both apps with the default selected', async ({ yak, page }) => {
    await yak.open('thread/files/editor', withApps([web, api]), previewTab);

    await expect(page.getByTestId('preview-app-web')).toHaveAttribute('aria-checked', 'true');
    await expect(page.getByTestId('preview-app-api')).toHaveAttribute('aria-checked', 'false');
    await expect(page.getByTestId('preview-frame')).toHaveAttribute('src', `${appOrigin}/`);
});

test('opens the api app at its own host and path, and keeps it across a reload', async ({ yak, page }) => {
    await yak.open('thread/files/editor', withApps([web, api]), previewTab);

    await page.getByTestId('preview-app-api').click();

    await expect(page.getByTestId('preview-app-api')).toHaveAttribute('aria-checked', 'true');
    await expect(page.getByTestId('preview-host')).toHaveText('t-acmeapp01--api.yak.example.com');
    await expect(page.getByTestId('preview-path')).toHaveValue('/v1');
    await expect(page.getByTestId('preview-frame')).toHaveAttribute('src', `${apiOrigin}/v1`);

    await page.getByTestId('preview-reload').click();
    await expect(page.getByTestId('preview-app-api')).toHaveAttribute('aria-checked', 'true');

    await page.reload();
    await expect(page.getByTestId('preview-app-api')).toHaveAttribute('aria-checked', 'true');
    await expect(page.getByTestId('preview-frame')).toHaveAttribute('src', `${apiOrigin}/v1`);
});

test('gives each app back the path it had last', async ({ yak, page }) => {
    await yak.open('thread/files/editor', withApps([web, api]), previewTab);

    await page.getByTestId('preview-path').fill('/dashboard');
    await page.getByTestId('preview-path').press('Enter');
    await expect(page.getByTestId('preview-frame')).toHaveAttribute('src', `${appOrigin}/dashboard`);

    await page.getByTestId('preview-app-api').click();
    await expect(page.getByTestId('preview-path')).toHaveValue('/v1');

    await page.getByTestId('preview-app-web').click();
    await expect(page.getByTestId('preview-path')).toHaveValue('/dashboard');
    await expect(page.getByTestId('preview-frame')).toHaveAttribute('src', `${appOrigin}/dashboard`);
});

test('falls back to the default app when the remembered app is gone', async ({ yak, page }) => {
    await page.addInitScript(() => {
        if (location.protocol === 'http:') {
            window.sessionStorage.setItem('yak.preview.app.thread01', 'removed');
        }
    });
    await yak.open('thread/files/editor', withApps([web, api]), previewTab);

    await expect(page.getByTestId('preview-app-web')).toHaveAttribute('aria-checked', 'true');
});

test('keeps an app that needs a rebuild focusable but not choosable, and says why', async ({ yak, page }) => {
    await yak.open('thread/files/editor', withApps([web, { ...api, url: null }]), previewTab);
    const button = page.getByTestId('preview-app-api');

    await expect(button).toHaveAttribute('aria-disabled', 'true');
    await expect(button).not.toHaveAttribute('disabled');
    await button.focus();
    await expect(page.getByRole('tooltip')).toHaveText('This app has no address yet');

    await button.click({ force: true });
    await expect(page.getByTestId('preview-app-web')).toHaveAttribute('aria-checked', 'true');
});

const childWeb: App = { name: 'web', url: 'https://t-def7654321.yak.example.com/', path: '/', isDefault: true, hasApi: false };
const childApi: App = { name: 'api', url: 'https://t-def7654321--api.yak.example.com/', path: '/', isDefault: false, hasApi: true };

/** The thread's own two apps, and a sub-thread sandbox with two apps of its own. */
const withSubThread = (props: Props): void => {
    withApps([web, api])(props);
    props.thread.preview.targets.push({ threadId: 'thread02', title: 'Try a second take', kind: 'implement', url: childWeb.url, state: 'ready', canRestore: false, apps: [childWeb, childApi] });
};

test('shows the apps of a sub-thread sandbox and opens its api on its own host, with the path of its app', async ({ yak, page }) => {
    await yak.open('thread/files/editor', withSubThread, previewTab);
    await page.getByTestId('preview-path').fill('/dashboard');
    await page.getByTestId('preview-path').press('Enter');

    await page.getByTestId('preview-target-picker').click();
    await page.getByTestId('preview-target-thread:thread02').click();

    await expect(page.getByTestId('preview-app-web')).toHaveAttribute('aria-checked', 'true');
    await expect(page.getByTestId('preview-path')).toHaveValue('/');
    await page.getByTestId('preview-app-api').click();

    await expect(page.getByTestId('preview-host')).toHaveText('t-def7654321--api.yak.example.com');
    await expect(page.getByTestId('preview-frame')).toHaveAttribute('src', `${childApi.url}`);
    expect(await page.evaluate(() => window.sessionStorage.getItem('yak.preview.app.thread02'))).toBe('api');
    expect(await page.evaluate(() => window.sessionStorage.getItem('yak.preview.app.thread01'))).toBeNull();
});

test('selects the first app with an address when the default app has none', async ({ yak, page }) => {
    await yak.open('thread/files/editor', withApps([{ ...web, url: null }, api]), previewTab);

    await expect(page.getByTestId('preview-app-api')).toHaveAttribute('aria-checked', 'true');
    await expect(page.getByTestId('preview-frame')).toHaveAttribute('src', `${apiOrigin}/v1`);
});

test('shows a note only on the app it was pinned on', async ({ yak, page }) => {
    serveFrames(yak);
    answerNoteStore(yak);
    yak.answer('GET', `${apiOrigin}/yak-notes.js`, { body: '', contentType: 'text/javascript' });
    yak.answer('GET', `${apiOrigin}/`, { body: appHtml(), contentType: 'text/html' });
    await yak.open('thread/files/preview', (props) => void withApps([web, { ...api, path: '/' }], true)(props as unknown as Props), previewTab);
    await expect(page.getByTestId('note-pin')).toHaveCount(1);

    await page.getByTestId('preview-app-api').click();
    await expect(page.getByTestId('preview-host')).toHaveText('t-acmeapp01--api.yak.example.com');
    await expect(page.getByTestId('note-pin')).toHaveCount(0);

    await page.getByTestId('preview-app-web').click();
    await expect(page.getByTestId('note-pin')).toHaveCount(1);
});

test('hides the width switch in a narrow panel and shows it in a wide one', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1000, height: 800 });
    await yak.open('thread/files/editor', withApps([web, api]), previewTab);
    await expect(page.getByTestId('preview-width-phone')).toBeVisible();

    await page.setViewportSize({ width: 420, height: 800 });
    await expect(page.getByTestId('preview-width-phone')).toBeHidden();
    await expect(page.getByTestId('preview-app-switcher')).toBeVisible();
});

test.describe('on the deployment page', () => {
    const apps = [
        { name: 'web', url: 'https://one.yak.example.com', shareUrl: 'https://one.yak.example.com/_share/abc/', isDefault: true, needsRebuild: false },
        { name: 'api', url: null, shareUrl: null, isDefault: false, needsRebuild: true },
    ];

    test('lists each app with its address, a share link only where one was minted, and the rebuild message', async ({ yak, page }) => {
        await yak.open('deployments/show', (props) => void (props.apps = apps));

        await expect(page.getByTestId('deployment-app-web')).toContainText('https://one.yak.example.com');
        await expect(page.getByTestId('deployment-app-web').getByTestId('deployment-app-share-url')).toHaveValue('https://one.yak.example.com/_share/abc/');
        await expect(page.getByTestId('deployment-app-api')).toContainText('Rebuild this preview to reach this app');
        await expect(page.getByTestId('deployment-app-api').getByTestId('deployment-app-share-url')).toHaveCount(0);
    });

    test('lists no apps card for a single app', async ({ yak, page }) => {
        await yak.open('deployments/show');

        await expect(page.getByTestId('deployment-apps')).toHaveCount(0);
    });
});

test('runs a thin bar along the address field until the frame has loaded, and again after a reload', async ({ yak, page }) => {
    let release: () => void = () => undefined;
    let gate = new Promise<void>((resolve) => (release = resolve));
    yak.answer('GET', `${appOrigin}/`, async () => {
        await gate;

        return { body: appHtml(false), contentType: 'text/html' };
    });
    await yak.open('thread/files/editor', withApps([web]), previewTab);

    await expect(page.getByTestId('preview-loading')).toBeVisible();
    release();
    await expect(page.getByTestId('preview-loading')).toHaveCount(0);

    gate = new Promise<void>((resolve) => (release = resolve));
    await page.getByTestId('preview-reload').click();
    await expect(page.getByTestId('preview-loading')).toBeVisible();
    release();
    await expect(page.getByTestId('preview-loading')).toHaveCount(0);
});
