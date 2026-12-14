import { expect, test } from './support/yak.ts';
import { appOrigin, previewTab } from './files/helpers.ts';

const apiOrigin = 'https://t-acmeapp01--api.yak.example.com';
type App = { name: string; url: string | null; path: string; isDefault: boolean };
type Props = { thread: { preview: { apps: App[]; state: string; targets: Array<{ state: string }> } }; appNotes?: unknown };

const web: App = { name: 'web', url: `${appOrigin}/`, path: '/', isDefault: true };
const api: App = { name: 'api', url: `${apiOrigin}/`, path: '/v1', isDefault: false };

/** The Preview tab with a plain running app, so that the frame is the bare preview frame. */
const withApps = (apps: App[]) => (props: Props): void => {
    props.thread.preview.apps = apps;
    props.thread.preview.state = 'ready';
    props.thread.preview.targets[0].state = 'ready';
    delete props.appNotes;
};

test('shows no switcher while the preview has one app', async ({ yak, page }) => {
    await yak.open('thread/files/editor', withApps([web]), previewTab);

    await expect(page.getByTestId('preview-frame')).toBeVisible();
    await expect(page.getByTestId('preview-app-switcher')).toHaveCount(0);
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
    await expect(page.getByRole('tooltip')).toHaveText('Rebuild this preview to reach this app');

    await button.click({ force: true });
    await expect(page.getByTestId('preview-app-web')).toHaveAttribute('aria-checked', 'true');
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
