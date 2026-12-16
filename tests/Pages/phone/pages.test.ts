import { expect, test } from '../support/yak.ts';
import { phone } from './helpers.ts';

const slug = 'a-repository-with-a-deliberately-long-slug-name';

test.describe('the dashboard on a phone', () => {
    test.use(phone);

    test('repositories stack into labelled rows, and a row opens the repository', async ({ yak, page }) => {
        await yak.open('phone/repositories');
        const row = page.getByTestId(`repo-row-${slug}`);
        await expect(row).toBeVisible();
        await expect(row).toHaveCSS('display', 'block');
        await expect(row.locator('td').first()).toHaveAttribute('data-label', 'Slug');
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

        await row.click();
        await yak.waitForSent('GET', /^\/repos\/.+/);
    });

    test('costs and analytics tables stack into labelled cells, with no sideways scroller', async ({ yak, page }) => {
        for (const name of ['costs/index', 'analytics/index']) {
            await yak.open(name);
            await expect(page.locator('tbody td[data-label]').first()).toBeAttached();
            expect(await page.evaluate(() => [...document.querySelectorAll('*')].some((element) => ['auto', 'scroll'].includes(getComputedStyle(element).overflowX) && element.scrollWidth > element.clientWidth + 2 && !element.closest('pre'))), `${name} has a sideways scroller`).toBe(false);
        }
    });

    test('a stat tile shows its hint as a caption', async ({ yak, page }) => {
        await yak.open('costs/index');
        await expect(page.getByTestId('stat-tile-hint').first()).toBeVisible();
    });

    test('the repository form shows its field hints under the field', async ({ yak, page }) => {
        await yak.open('phone/repository-edit');
        await expect(page.getByText('Shown in the dashboard and in task lists.')).toBeVisible();
    });

    test('a long-lived deployment says when it hibernates', async ({ yak, page }) => {
        await yak.open('deployments/index');
        await expect(page.getByText('Hibernates after').first()).toBeVisible();
    });

    test('keeps the skills catalog states on a phone', async ({ yak, page }) => {
        await yak.open('phone/skills');
        await expect(page.getByTestId('skills-catalog')).toHaveAttribute('data-state', 'ready');

        await yak.open('phone/skills', (props) => { props.catalog = { state: 'loading', data: null, updatedAt: null, error: null }; });
        await expect(page.getByTestId('skills-catalog')).toHaveAttribute('data-state', 'loading');

        await yak.open('phone/skills', (props) => { props.catalog = { state: 'unreachable', data: null, updatedAt: null, error: 'No answer.' }; });
        await expect(page.getByTestId('skills-catalog')).toHaveAttribute('data-state', 'unreachable');
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    });

    test('the skills header folds its secondary action into a menu and keeps the search visible', async ({ yak, page }) => {
        await yak.open('phone/skills');
        await expect(page.getByTestId('open-install-from-url')).toBeVisible();
        await expect(page.getByTestId('skills-search')).toBeVisible();
        await expect(page.getByTestId('refresh-marketplaces')).toBeHidden();
        await page.getByTestId('page-header-overflow-menu').click();
        await expect(page.getByRole('menuitem', { name: 'Refresh marketplaces' })).toBeVisible();
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    });
});

test.describe('the dashboard on a desktop', () => {
    test('repositories stay a table', async ({ yak, page }) => {
        await yak.open('phone/repositories');
        await expect(page.getByTestId(`repo-row-${slug}`)).toHaveCSS('display', 'table-row');
    });

    test('a stat tile keeps its hint behind the icon', async ({ yak, page }) => {
        await yak.open('costs/index');
        await expect(page.getByTestId('stat-tile-hint').first()).toBeHidden();
        await expect(page.getByTestId('cost-basis-note')).toBeVisible();
    });

    test('the skills header shows its secondary action as a button', async ({ yak, page }) => {
        await yak.open('phone/skills');
        await expect(page.getByTestId('refresh-marketplaces')).toBeVisible();
        await expect(page.getByTestId('open-install-from-url')).toBeVisible();
        await expect(page.getByTestId('page-header-overflow-menu')).toBeHidden();
    });
});
