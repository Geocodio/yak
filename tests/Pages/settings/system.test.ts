import { existsSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { expect, savedPage, test } from '../support/yak.ts';
import { flash } from './helpers.ts';
import { openPalette } from '../shell/helpers.ts';
import { composeLook } from '../../../resources/js/look/look.ts';

test.describe('the system section', () => {
    test('shows the package pages inside the Yak layout and moves between them', async ({ yak, page }) => {
        const saved = await yak.open('settings/system');
        yak.answer('GET', '/system/p/events', () => ({
            json: { ...saved, url: '/system/p/events', props: { ...saved.props, path: 'p/events' } },
            headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' },
        }));

        await expect(page.getByTestId('system-body')).toBeVisible();
        await expect(page.locator('[data-testid="system-nav"] a[href="/system/p/dashboard"]')).toHaveAttribute('aria-current', 'page');
        await expect(page.locator('[data-testid="system-nav"] a').first()).toHaveAttribute('href', '/system/servers');
        await page.locator('[data-testid="system-nav"] a[href="/system/p/events"]').click();

        await expect(page).toHaveURL('/system/p/events');
        await expect(page.locator('[data-testid="system-nav"] a[href="/system/p/events"]')).toHaveAttribute('aria-current', 'page');
    });

    test('mounts the package pages again when the theme changes, also between two dark ones', async ({ yak, page }) => {
        const { parts } = savedPage('settings/look').props;
        const look = (theme: string) => composeLook({ theme, font: 'plex', mode: 'system' }, parts);
        yak.answer('PATCH', '/settings/look', { json: { look: look('volt'), previous: look('forest') } });
        await yak.open('settings/system', (props) => {
            props.look = look('forest');
        });
        const body = await page.getByTestId('system-body').elementHandle();

        await openPalette(page);
        await page.getByTestId('app-palette').fill('volt');
        await page.getByTestId('palette-action-look-theme-volt').click();

        await expect(page.locator('body')).toHaveCSS('background-color', 'rgb(11, 19, 2)');
        await expect.poll(() => body?.evaluate((element) => element.isConnected)).toBe(false);
        await expect(page.getByTestId('system-body')).toBeVisible();
    });
});

test.describe('the cost dashboard', () => {
    test('asks for the period that the person picks and shows what the server answers', async ({ yak, page }) => {
        await yak.open('settings/costs');
        yak.answer('GET', '/costs', (sent) => {
            yak.props.filters.period = sent.query.period ?? yak.props.filters.period;
        });

        await expect(page.getByText('Spend · daily view')).toBeVisible();
        await page.getByRole('button', { name: 'Weekly' }).click();
        await expect(page.getByText('Spend · weekly view')).toBeVisible();
        await page.getByRole('button', { name: 'Monthly' }).click();
        await expect(page.getByText('Spend · monthly view')).toBeVisible();
        expect(yak.sentTo('GET', '/costs').map((sent) => sent.query.period).slice(-2)).toEqual(['weekly', 'monthly']);
    });

    test('says that the Claude Code figures are estimates, not a bill', async ({ yak, page }) => {
        await yak.open('settings/costs');

        await expect(page.getByText('Claude Code figures are estimates, not a bill.')).toBeVisible();
        await expect(page.getByText('Claude Code (est. list price)').first()).toBeVisible();
    });
});

test.describe('the channels', () => {
    test('shows the email channel with its address', async ({ yak, page }) => {
        await yak.open('settings/channels');

        await expect(page.getByTestId('channel-row-email')).toContainText('Forward an email with a note on top');
        await expect(page.getByTestId('email-channel-address')).toContainText('yak@yak.example.test');
        await expect(page.getByTestId('email-channel-address')).toContainText('Manage your addresses');
        await expect(page.getByTestId('copy-address')).toBeVisible();
    });
});

const unreadable = { state: 'unreachable', data: null, updatedAt: null, error: 'The command line tool did not answer.' };
const loading = { state: 'loading', data: null, updatedAt: null, error: null };

test.describe('the skills', () => {
    test('lists the installed marketplaces and the available plugins once the catalog is ready', async ({ yak, page }) => {
        await yak.open('settings/skills');

        await expect(page.getByTestId('skills-catalog')).toHaveAttribute('data-state', 'ready');
        await expect(page.getByTestId('marketplace-acme-plugins')).toBeVisible();
        await expect(page.getByTestId('install-demo-plugin@acme-plugins')).toBeVisible();
    });

    test('shows a skeleton while the catalog is being read', async ({ yak, page }) => {
        await yak.open('settings/skills', (props) => { props.catalog = loading; });

        await expect(page.getByTestId('skills-catalog')).toHaveAttribute('data-state', 'loading');
        await expect(page.getByTestId('install-demo-plugin@acme-plugins')).toHaveCount(0);
    });

    test('says so when the catalog cannot be read, with a retry', async ({ yak, page }) => {
        await yak.open('settings/skills', (props) => { props.catalog = unreadable; });

        await expect(page.getByTestId('skills-catalog')).toHaveAttribute('data-state', 'unreachable');
        await expect(page.getByText('Could not reach the plugin marketplaces.')).toBeVisible();
        await expect(page.getByRole('button', { name: /retry/i })).toBeVisible();
    });

    test('installs a plugin and says so', async ({ yak, page }) => {
        await yak.open('settings/skills');
        yak.answer('POST', '/skills', () => {
            flash(yak, { success: 'Installed demo-plugin' });
        });

        await expect(page.getByText('demo-plugin').first()).toBeVisible();
        await page.getByTestId('install-demo-plugin@acme-plugins').click();

        expect((await yak.waitForSent('POST', '/skills')).body).toEqual({ name: 'demo-plugin', marketplace: 'acme-plugins' });
        await expect(page.getByLabel('Notifications').getByText('Installed demo-plugin')).toBeVisible();
    });

    test('shows a member the plugins without the controls to change them', async ({ yak, page }) => {
        const installed = { key: 'review@acme-plugins', name: 'review', marketplace: 'acme-plugins', version: '1.0.0', enabled: true, installedAgo: '2 days ago', lastUpdatedAgo: null };
        await yak.open('settings/skills', (props) => {
            props.auth.user.isAdmin = false;
            props.catalog.data.installed = [installed];
        });

        await expect(page.getByTestId('installed-review@acme-plugins')).toContainText('Enabled');
        await expect(page.getByTestId('available-demo-plugin@acme-plugins')).toBeVisible();
        await expect(page.getByText('Only an admin can install, update or remove plugins and marketplaces.')).toBeVisible();
        await expect(page.getByTestId(/^(install|update|uninstall|toggle|remove-marketplace|add-marketplace)-|^(refresh-marketplaces|open-install-from-url)$/)).toHaveCount(0);
    });

    test('asks the server for a category and for the next page', async ({ yak, page }) => {
        await yak.open('settings/skills');
        yak.answer('GET', '/skills', (sent) => {
            yak.props.filters.category = sent.query.category ?? '';
            yak.props.catalog.data.available.page = Number(sent.query.page ?? 1);
        });

        await expect(page.getByTestId('category-testing')).toBeVisible();
        await page.getByTestId('category-testing').click();
        expect((await yak.waitForSent('GET', '/skills', 2)).query).toMatchObject({ category: 'testing' });

        await page.getByTestId('category-all').click();
        await page.getByTestId('available-next').click();
        expect((await yak.waitForSent('GET', '/skills', 4)).query).toMatchObject({ page: '2' });
        await expect(page.getByText(/Page 2 of 2/)).toBeVisible();
    });
});

test.describe('the review settings of a repository', () => {
    test('says that no fallback owner is set while the gate is on', async ({ yak, page }) => {
        await yak.open('settings/repository-review');

        await expect(page.getByText('Concerns present')).toBeVisible();
        await expect(page.getByTestId('co-owner-gate-status')).toBeVisible();
        await expect(page.getByText('No fallback owner is set.')).toBeVisible();
        await expect(page.getByText('No fallback owner', { exact: true })).toBeVisible();
    });

    test('names the fallback owner when it resolves', async ({ yak, page }) => {
        await yak.open('settings/repository-review-fallback');

        await expect(page.getByText('Fallback owner')).toBeVisible();
        await expect(page.getByTestId('co-owner-gate-status')).toContainText('Priya Shah');
        await expect(page.getByTestId('co-owner-gate-callout')).toHaveCount(0);
    });

    test('says that the gate is off', async ({ yak, page }) => {
        await yak.open('settings/repository-review', (props) => {
            props.coOwnerGate.data.mode = 'off';
        });

        const status = page.getByTestId('co-owner-gate-status');
        await expect(status).toContainText('The gate is off for this repository.');
        await expect(status).toContainText('people with only read access on GitHub can open pull requests through Yak alone');
        await expect(status).toContainText('Not used while the gate is off.');
    });
});

const hasPreview = existsSync(join(import.meta.dirname, '../../../public/vendor/video-preview.js'));

test.describe('the video theme preview', () => {
    // On GitHub the workflow builds the preview, so a missing one fails there.
    test.skip(!hasPreview && !process.env.CI, 'public/vendor/video-preview.js is not built: see "Build the video preview" in .github/workflows/browser.yml.');

    // The preview loads its fonts from the font service, which a page test does not reach: every font file is one local file.
    test.beforeEach(async ({ page, yak }) => {
        expect(yak).toBeDefined();
        const directory = join(import.meta.dirname, '../../../public/build/assets');
        const font = readdirSync(directory).find((file) => file.endsWith('.woff2')) as string;
        await page.route(/fonts\.googleapis\.com/, (route) => route.fulfill({ contentType: 'text/css', body: '' }));
        await page.route(/fonts\.gstatic\.com/, (route) => route.fulfill({ path: join(directory, font), contentType: 'font/woff2' }));
    });

    const preview = (page: import('playwright/test').Page) => page.getByTestId('video-theme-preview');

    test('opens on the first shot, paints a still of every moment, and follows a colour and a font', async ({ yak, page }) => {
        await yak.open('settings/video', (props) => {
            props.previewAvailable = true;
        });

        await expect(preview(page)).toContainText('Captions name what changed');
        await expect(preview(page)).toHaveAttribute('data-theme', /#c4744a/);
        await expect.poll(() => page.evaluate(() => [...document.querySelectorAll('[data-testid="video-theme-preview"] *')].some((node) => (node as HTMLElement).innerText?.includes('Captions name') && Number(getComputedStyle(node).opacity) < 0.9))).toBe(false);

        const cards = page.locator('[data-testid^="preview-card-"]');
        await expect(cards).toHaveCount(3);
        await expect(cards).toHaveText([/Captions name/, /Captions name/, /What changed.*acme\/example-site/s]);
        for (const card of await cards.all()) {
            await expect(card.locator('[data-card-surface] > *').first()).toBeAttached();
        }

        await page.locator('input[name="colors.accent"]').fill('#112233');
        await expect(preview(page)).toHaveAttribute('data-theme', /#112233/);

        await page.getByTestId('font-picker-display').click();
        await page.getByTestId('font-option-display-Fraunces').click();
        await expect(preview(page)).toHaveAttribute('data-theme', /Fraunces/);
    });

    test('moves the selection to a block when its chip is clicked', async ({ yak, page }) => {
        await yak.open('settings/video', (props) => {
            props.previewAvailable = true;
        });

        await expect(page.getByTestId('preview-card-shot')).toHaveAttribute('aria-pressed', 'true');
        await page.getByTestId('preview-chip-summary').click();
        await expect(page.getByTestId('preview-card-summary')).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByTestId('preview-card-shot')).toHaveAttribute('aria-pressed', 'false');
    });

    test('serves the bundle and the still that it resolves through the static base', async ({ yak, page }) => {
        await yak.open('settings/video', (props) => {
            props.previewAvailable = true;
        });

        await expect(preview(page)).toContainText('Captions name what changed');
        const probe = await page.evaluate(async () => ({
            bundle: (await fetch('/vendor/video-preview.js')).status,
            still: (await fetch('/vendor/v3/preview-still.jpg')).status,
            staticBase: (window as unknown as { remotion_staticBase?: string }).remotion_staticBase,
        }));
        expect(probe).toEqual({ bundle: 200, still: 200, staticBase: '/vendor' });
    });
});
