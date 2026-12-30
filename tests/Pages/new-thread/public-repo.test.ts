import { expect, test } from '../support/yak.ts';

const fixture = 'new-thread/public-repos';
const strip = (page: import('playwright/test').Page) => page.getByTestId('public-repo-strip');

test('shows no strip and no badge for private repos', async ({ yak, page }) => {
    await yak.open('new-thread/ready');

    await expect(strip(page)).toHaveCount(0);
    await expect(page.getByTestId('public-repo-badge')).toHaveCount(0);
});

test('a public repo alone shows the badge and no strip', async ({ yak, page }) => {
    await yak.open(fixture, (props) => {
        props.defaultRepo = 'acme/cli';
    });

    await expect(page.getByTestId('start-thread-repo')).toContainText('Public repo');
    await expect(strip(page)).toHaveCount(0);
});

test('a public repo next to a private one shows the mixed strip and the fixed Context label', async ({ yak, page }) => {
    await yak.open(fixture);
    yak.answer('GET', '/threads/new/repository-access', () => ({ json: { allowed: true, reason: null } }));

    await page.getByTestId('add-repo').click();
    await page.getByRole('option', { name: 'acme/cli' }).click();

    await expect(strip(page)).toHaveText('Public repo. The acme/cli part runs in its own sub-thread with limited access. The rest of this thread works as usual.');
    const chip = page.getByTestId('repo-chip').filter({ hasText: 'acme/cli' });
    await expect(chip.getByTestId('public-repo-badge')).toBeVisible();
    await expect(chip).toContainText('Context');
    await expect(chip.getByTestId('repo-role')).toHaveCount(0);
});

test('a private repo next to a public one that was picked first decides the account', async ({ yak, page }) => {
    await yak.open(fixture, (props) => {
        const [main] = props.picker.accounts;
        props.picker.accounts = [{ ...main, id: 1, name: 'Main' }, { ...main, id: 2, name: 'Work' }];
        props.picker.defaultsByRepo['acme/app'].accountId = 2;
        props.defaultRepo = 'acme/cli';
    });
    yak.answer('GET', '/threads/new/repository-access', () => ({ json: { allowed: true, reason: null } }));
    const account = page.getByRole('button', { name: 'Claude account' });
    await expect(account).toContainText('Main');

    await page.getByTestId('add-repo').click();
    await page.getByRole('option', { name: 'acme/app' }).click();

    await expect(account).toContainText('Work');
    await expect(page.getByTestId('start-account-mismatch')).toContainText('acme/cli is set to run on Main.');
});

test('two public repos block Start and say why', async ({ yak, page }) => {
    await yak.open(fixture, (props) => {
        props.defaultRepo = 'acme/cli';
    });
    yak.answer('GET', '/threads/new/repository-access', () => ({ json: { allowed: true, reason: null } }));

    await page.getByTestId('start-thread-description').fill('Retry failed uploads');
    await expect(page.getByTestId('start-thread-submit')).toBeEnabled();
    await page.getByTestId('add-repo').click();
    await page.getByRole('option', { name: 'acme/sdk' }).click();

    await expect(page.getByTestId('public-repos-refusal')).toHaveText('Start one thread for each public repo.');
    await expect(strip(page)).toHaveCount(0);
    await expect(page.getByTestId('start-thread-submit')).toBeDisabled();
});

test('a repo whose visibility is not known yet gets no badge, and still counts as public', async ({ yak, page }) => {
    await yak.open(fixture, (props) => {
        props.defaultRepo = 'acme/sdk';
    });
    yak.answer('GET', '/threads/new/repository-access', () => ({ json: { allowed: true, reason: null } }));
    await expect(page.getByTestId('public-repo-badge')).toHaveCount(0);

    await page.getByTestId('add-repo').click();
    await page.getByRole('option', { name: 'acme/app' }).click();

    await expect(strip(page)).toContainText('The acme/sdk part runs in its own sub-thread');
});

test('the @ menu marks public repos with the badge', async ({ yak, page }) => {
    await yak.open(fixture);

    await page.getByTestId('start-thread-description').fill('Fix @cl');

    await expect(page.getByTestId('at-repo-option').filter({ hasText: 'acme/cli' }).getByTestId('public-repo-badge')).toBeVisible();
});

test('the badge in a row keeps its name for a screen reader when only the globe shows', async ({ yak, page }) => {
    await yak.open(fixture);

    await page.getByTestId('start-thread-repo').click();

    await expect(page.getByRole('option', { name: /acme\/cli/ }).getByRole('img', { name: 'Public repo' })).toBeVisible();
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 800 } });

    test('a long repo name stays on one line inside its chip', async ({ yak, page }) => {
        const longName = 'acme/command-line-interface-with-a-very-long-name';
        await yak.open(fixture, (props) => {
            props.repos[1].slug = longName;
            props.defaultRepo = longName;
        });

        const chip = page.getByTestId('repo-chip').first();
        const name = chip.getByTestId('repo-chip-name');
        await expect(name).toHaveAttribute('title', longName);
        const chipBox = (await chip.boundingBox())!;
        const nameBox = (await name.boundingBox())!;
        expect(chipBox.x + chipBox.width).toBeLessThanOrEqual(390);
        expect(nameBox.height).toBeLessThan(24);
        expect(nameBox.x + nameBox.width).toBeLessThanOrEqual(chipBox.x + chipBox.width);
    });
});

test('Start is enabled for a public repo with text, and says why when two public repos are picked', async ({ yak, page }) => {
    await yak.open(fixture, (props) => {
        props.defaultRepo = 'acme/cli';
    });
    yak.answer('GET', '/threads/new/repository-access', () => ({ json: { allowed: true, reason: null } }));

    await page.getByTestId('start-thread-description').fill('Add a retry option to the upload command.');
    await expect(page.getByTestId('start-thread-submit')).toBeEnabled();
    await expect(page.getByTestId('start-thread-submit')).not.toHaveCSS('cursor', 'not-allowed');

    await page.getByTestId('add-repo').click();
    await page.getByRole('option', { name: 'acme/sdk' }).click();

    await expect(page.getByTestId('start-thread-submit')).toBeDisabled();
    await expect(page.getByTestId('start-thread-submit')).toHaveAccessibleDescription('Start one thread for each public repo.');
});

test('the names in the repo picker line up with and without the globe', async ({ yak, page }) => {
    await yak.open(fixture);

    await page.getByTestId('start-thread-repo').click();
    // The rows are measured once the popup has finished its open animation.
    await page.getByTestId('repo-search-menu').evaluate((menu) => Promise.all(menu.getAnimations({ subtree: true }).map((animation) => animation.finished)));

    const left = async (name: RegExp) => (await page.getByRole('option', { name }).locator('span.truncate').boundingBox())!.x;
    expect(await left(/acme\/cli/)).toBeCloseTo(await left(/^acme\/app/), 0);
    expect(await left(/acme\/sdk/)).toBeCloseTo(await left(/acme\/cli/), 0);
});
