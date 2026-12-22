import { expect, test } from '../support/yak.ts';

const asksForPreview = (yak: import('../support/yak.ts').Yak) => yak.sent.some((sent) => sent.path.includes('/preview/'));

test('says that there is no page yet in a thread without a repository, and leaves the sandbox asleep', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1300, height: 800 });
    await yak.open('thread/families/no-repository');

    await expect(page.getByTestId('thread-no-repository-pill')).toContainText('No repository');
    await page.getByTestId('thread-dock-toggle-preview').click();
    await expect(page.getByTestId('preview-empty')).toContainText('No page yet');
    for (const text of ['Waking your preview', 'preview.yml', 'Embedded from']) {
        await expect(page.getByText(text)).toHaveCount(0);
    }
    expect(asksForPreview(yak)).toBe(false);
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('says that there is no page yet', async ({ yak, page }) => {
        await yak.open('thread/families/no-repository');
        await page.getByTestId('thread-phone-tab-preview').click();

        await expect(page.getByTestId('preview-empty')).toContainText('No page yet');
        expect(asksForPreview(yak)).toBe(false);
    });
});

test('opens a shared page in a thread without a repository, with no target picker and no preview request', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1300, height: 800 });
    yak.answer('GET', /\/files\/.+/, { body: '<h1>Meridian Clinics</h1>', contentType: 'text/html' });
    await yak.open('thread/families/no-repository-with-page');
    await page.getByTestId('thread-shared-files').getByTestId('shared-file-open').click();

    await expect(page.getByTestId('shared-file-view')).toBeVisible();
    await expect(page.getByTestId('output-frame').contentFrame().getByText('Meridian Clinics')).toBeVisible();
    await expect(page.getByTestId('preview-target-picker')).toHaveCount(0);
    expect(asksForPreview(yak)).toBe(false);
});

test('a thread that only reads a repository says so, and offers no pull request', async ({ yak, page }) => {
    await yak.open('thread/families/read-only-repository');

    await expect(page.getByTestId('thread-header-meta')).toContainText('acme/docsRead only');
    await expect(page.getByTestId('thread-header-diff')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Open PR' })).toHaveCount(0);
    await expect(page.getByTestId('pull-requests-none')).toHaveText('No pull requestsacme/docs is read only in this thread.');
    await expect(page.getByTestId('environment-repository-acme/docs')).toContainText('Read only');
    await expect(page.getByTestId('environment-repository-workspace')).toHaveCount(0);
});
