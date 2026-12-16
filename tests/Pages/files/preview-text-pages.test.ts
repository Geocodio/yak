import { expect, savedPage, test } from '../support/yak.ts';
import { answerNoteStore, appOrigin, previewTab, serveFrames } from './helpers.ts';

const markdown = "---\ntitle: 'Pricing'\n---\n\n# Pricing\n\n- 2,500 lookups free per day\n\n```\ncode line\n```\n";
const dashboardRead = { 'Access-Control-Allow-Origin': 'http://yak.test', 'Access-Control-Allow-Credentials': 'true' };

test.beforeEach(({ yak }) => {
    serveFrames(yak);
    answerNoteStore(yak);
});

test('a preview link in a reply is a card that opens the page in Preview', async ({ yak, page }) => {
    const events = savedPage('thread/files/preview').answers!['/threads/thread01/events'];
    const reply = events.events.findLast((event: { data: { blocks?: { type: string }[] } }) => event.data.blocks?.some((block) => block.type === 'text'));
    reply.data.blocks = [{ type: 'text', text: 'Spot-check [/pricing.md](preview:/pricing.md).', html: '<p>Spot-check <a href="preview:/pricing.md">/pricing.md</a>.</p>' }];
    yak.answer('GET', '/threads/thread01/events', { json: events });
    yak.answer('GET', `${appOrigin}/pricing.md`, { body: markdown, contentType: 'text/markdown', headers: dashboardRead });
    await yak.open('thread/files/preview');

    await page.getByTestId('preview-page-card').click();

    await expect(page.getByTestId('preview-path')).toHaveValue('/pricing.md');
    await expect(page.getByTestId('preview-text-page')).toContainText('2,500 lookups free per day');
});

test('a text page shows highlighted, without the notes line, and Raw frames it', async ({ yak, page }) => {
    yak.answer('GET', `${appOrigin}/pricing.md`, { body: markdown, contentType: 'text/markdown', headers: dashboardRead });
    await yak.open('thread/files/preview', undefined, previewTab);
    await page.getByTestId('preview-path').fill('/pricing.md');
    await page.getByTestId('preview-path').press('Enter');

    const text = page.getByTestId('preview-text-page');
    await expect(text.locator('.hljs-section')).toHaveText('# Pricing');
    await expect(text.locator('.hljs-attr')).toHaveText('title:');
    await expect(text.locator('.hljs-code')).toHaveCount(3);
    await expect(page.getByTestId('app-notes-unavailable')).toHaveCount(0);
    await expect(page.getByTestId('note-mode-toggle')).toHaveCount(0);

    await page.getByTestId('preview-text-raw').click();
    await expect(page.getByTestId('preview-frame')).toHaveAttribute('src', `${appOrigin}/pricing.md`);

    await page.getByTestId('preview-text-raw').click();
    await expect(text.locator('.hljs-section')).toHaveText('# Pricing');
});

test('a text page the dashboard may not read shows in the plain frame', async ({ yak, page }) => {
    yak.answer('GET', `${appOrigin}/pricing.md`, { status: 403, body: '<html><body>Sign in</body></html>', contentType: 'text/html' });
    await yak.open('thread/files/preview', undefined, previewTab);
    await page.getByTestId('preview-path').fill('/pricing.md');
    await page.getByTestId('preview-path').press('Enter');

    await expect(page.getByTestId('preview-frame')).toHaveAttribute('src', `${appOrigin}/pricing.md`);
    await expect(page.getByTestId('preview-text-page')).toHaveCount(0);
});

test('Preview docs sit behind the question mark in the toolbar', async ({ yak, page }) => {
    await yak.open('thread/files/preview', undefined, previewTab);

    await expect(page.getByTestId('preview-toolbar').getByTestId('preview-docs')).toBeVisible();
    await expect(page.getByTestId('preview-panel')).not.toContainText('Yak removes the frame headers');
});
