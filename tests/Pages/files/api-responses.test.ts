import type { Page } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';
import { previewTab } from './helpers.ts';

/* The response of the request client: the body, the earlier responses, Compare and the menu. The server is the saved page `thread/api-requests`. */
const list = '/threads/thread01/api-requests';
const bodyOf = (id: string) => `/threads/thread01/api-responses/${id}`;
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Json = any;

type Header = { name: string; value: string };

/** Adds a response to a request of the saved page, with the body and headers that the body route answers. `newest` puts it first. */
function addResponse(yak: Yak, requestId: string, id: string, change: Json, body: string | null, headers: Header[] = [], newest = false): void {
    const request = (yak.answers[list].requests as Json[]).find((candidate) => candidate.id === requestId);
    const response = { ...structuredClone(request.responses[0]), id, ...change };
    if (newest) {
        request.responses.unshift(response);
    } else {
        request.responses.push(response);
    }
    yak.answers[bodyOf(id)] = { id, body, headers, contentType: response.contentType, bodyBytes: response.bodyBytes, cutBytes: response.cutBytes, isBodyCut: response.isBodyCut };
}

async function openRequests(yak: Yak, page: Page, change?: (props: Json) => void): Promise<void> {
    await yak.open('thread/api-requests', change, previewTab);
    await page.getByTestId('preview-view-requests').click();
    await expect(page.getByTestId('api-requests-view')).toBeVisible();
    await page.getByTestId('api-request-item-apireq01').click();
    await expect(page.getByTestId('api-response-status')).toBeVisible();
}

const value = (page: Page, name: string) => page.getByLabel(`${name} value`, { exact: true });
const note = (page: Page) => page.getByTestId('api-response');
const sentences = {
    changed: 'The code changed after this was sent. Send it again to check the current code.',
    running: 'Yak is changing the code. This response may come from unfinished work.',
    same: 'Same response as before the code change. If you expected a difference, the app may have answered from a cache, or it may not have reloaded.',
    edited: 'This response is from before your changes. Send the request to update it.',
};

test('an older response shows its body and what was sent then, and the menu waits for unsent changes', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    addResponse(yak, 'apireq01', 'apireq01old', { status: 200, createdAt: '2026-03-02T09:00:00+00:00' }, '{"results":[],"from":"older"}');
    yak.answer('GET', `${list}/apireq01`, ({ query }) => ({
        json: { id: 'apireq01', response: { id: query.response ?? 'apireq01r', method: 'GET', path: '/v2/geocode', parameters: [{ name: 'q', value: 'Main St', isOn: true }, { name: 'min_accuracy', value: query.response === 'apireq01old' ? '0.3' : '0.8', isOn: true }], headers: [], body: '', keyLabel: 'Geocoding key' } },
    }));
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();
    await expect(value(page, 'min_accuracy')).toHaveValue('0.8');

    await page.getByLabel('Response shown').selectOption('apireq01old');
    await expect(page.getByTestId('api-response-body')).toContainText('older');
    await expect(value(page, 'min_accuracy')).toHaveValue('0.3');

    await value(page, 'min_accuracy').fill('0.9');
    await expect(page.getByLabel('Response shown')).toBeDisabled();
});

test('after an edit the response fades and says why', async ({ yak, page }) => {
    await openRequests(yak, page);
    await expect(note(page).getByText(sentences.edited)).toHaveCount(0);
    await expect(page.getByTestId('api-response-body')).toHaveCSS('opacity', '1');

    await value(page, 'min_accuracy').fill('0.5');
    await expect(note(page).getByText(sentences.edited)).toBeVisible();
    await expect(page.getByTestId('api-response-body')).toHaveCSS('opacity', '0.5');
});

test('the code sentences follow the fingerprints and the running turn, and a null fingerprint shows none', async ({ yak, page }) => {
    await openRequests(yak, page, () => undefined);
    const meta = yak.answers[list];
    const request = (meta.requests as Json[])[3];
    expect(request.id).toBe('apireq01');

    request.responses[0].codeFingerprint = 'tree-a';
    meta.threadFingerprint = null;
    await page.reload();
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();
    await expect(page.getByTestId('api-response-status')).toBeVisible();
    for (const text of [sentences.changed, sentences.running, sentences.same]) {
        await expect(page.getByText(text)).toHaveCount(0);
    }

    meta.threadFingerprint = 'tree-b';
    yak.append('api_requests.changed', {});
    await expect(page.getByText(sentences.changed)).toBeVisible();
    await expect(page.getByTestId('api-response-body')).toHaveCSS('opacity', '0.5');

    meta.isTurnRunning = true;
    yak.append('api_requests.changed', {});
    await expect(page.getByText(sentences.running)).toBeVisible();
    await expect(page.getByText(sentences.changed)).toHaveCount(0);
});

test('a response equal to the one before a code change says so', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    const request = (yak.answers[list].requests as Json[]).find((candidate) => candidate.id === 'apireq01');
    request.responses[0].codeFingerprint = 'tree-b';
    yak.answers[list].threadFingerprint = 'tree-b';
    const same = yak.answers[bodyOf('apireq01r')].body;
    addResponse(yak, 'apireq01', 'apireq01old', { codeFingerprint: 'tree-a' }, same);
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();
    await expect(page.getByText(sentences.same)).toBeVisible();

    yak.answers[bodyOf('apireq01old')].body = '{"results":[],"other":true}';
    await page.reload();
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();
    await expect(page.getByTestId('api-response-body')).toContainText('formatted_address');
    await expect(page.getByText(sentences.same)).toHaveCount(0);
});

const lines = (count: number, change: (index: number) => string = (index) => `row-${index}`) => JSON.stringify({ rows: Array.from({ length: count }, (_, index) => ({ id: index, note: change(index) })) }, null, 1);

test('Compare lists the changed headers, folds what is the same and lets another response be picked', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    const before = lines(80);
    const after = lines(80, (index) => (index === 40 ? 'row-40-changed' : `row-${index}`));
    yak.answers[bodyOf('apireq01r')] = { ...yak.answers[bodyOf('apireq01r')], body: after, headers: [{ name: 'Date', value: 'Mon' }, { name: 'X-Version', value: '2' }, { name: 'X-New', value: 'yes' }, { name: 'Content-Type', value: 'application/json' }] };
    addResponse(yak, 'apireq01', 'apireq01old', { status: 422, durationMs: 120, createdAt: '2026-03-02T09:00:00+00:00' }, before, [{ name: 'Date', value: 'Sun' }, { name: 'X-Version', value: '1' }, { name: 'X-Old', value: 'yes' }, { name: 'Content-Type', value: 'application/json' }]);
    addResponse(yak, 'apireq01', 'apireq01older', { status: 500, durationMs: 300, createdAt: '2026-03-02T08:00:00+00:00' }, '{"error":true}');
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();

    await page.getByRole('button', { name: 'Compare', exact: true }).click();
    const headers = page.getByTestId('api-compare-headers');
    await expect(headers).toContainText('X-Version');
    await expect(headers).toContainText('X-New');
    await expect(headers).toContainText('X-Old');
    await expect(headers).not.toContainText('Date');
    await expect(headers).not.toContainText('Content-Type');

    const compare = page.getByTestId('api-compare-body');
    await expect(compare.locator('.cm-changedLine').first()).toBeVisible();
    await expect(compare.getByText('row-40-changed')).toBeVisible();
    await expect(compare.locator('.cm-collapsedLines').first()).toBeVisible();
    await expect(page.getByTestId('api-compare-title')).toContainText('422');
    await expect(page.getByTestId('api-compare-title')).toContainText('120 ms');
    await expect(page.getByTestId('api-compare-title')).toContainText('200');
    await expect(page.getByTestId('api-compare-title')).toContainText('84 ms');

    await page.getByLabel('Compare with').selectOption('apireq01older');
    await expect(page.getByTestId('api-compare-title')).toContainText('500');
    await expect(compare).toContainText('error');
});

test('without an earlier response there is no Compare button', async ({ yak, page }) => {
    await openRequests(yak, page);
    await expect(page.getByRole('button', { name: 'Compare', exact: true })).toHaveCount(0);
});

test('a search finds a line that is not on the screen, and lines can be folded', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    yak.answers[bodyOf('apireq01r')].body = lines(600);
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();
    const body = page.getByTestId('api-response-body');
    await expect(body.locator('.cm-foldGutter')).toBeVisible();
    await expect(body.locator('.cm-line', { hasText: '"row-598"' })).toHaveCount(0);

    await body.getByRole('textbox').focus();
    await page.keyboard.press('ControlOrMeta+f');
    await body.locator('.cm-search input[name=search]').pressSequentially('row-598');
    await page.keyboard.press('Enter');
    await expect(body.locator('.cm-line', { hasText: '"row-598"' })).toBeVisible();
});

test('an HTML body is shown as text and its script does not run', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    addResponse(yak, 'apireq01', 'apireq01html', { contentType: 'text/html', status: 200 }, '<h1>Hi</h1><script>window.__ran = true</script>', [], true);
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();

    const body = page.getByTestId('api-response-body');
    await expect(body).toContainText('<script>window.__ran = true</script>');
    await expect(body.locator('h1, script')).toHaveCount(0);
    expect(await page.evaluate(() => (window as Json).__ran)).toBeUndefined();
});

test('a cut body says how much is shown, and an image shows its type and size', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    addResponse(yak, 'apireq01', 'apireq01cut', { bodyBytes: 6710886, cutBytes: 6710886 - 1048576, isBodyCut: true }, '{"results":[]}', [], true);
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();
    await expect(page.getByText('Showing the first 1 MB of 6.4 MB.')).toBeVisible();

    addResponse(yak, 'apireq01', 'apireq01image', { contentType: 'image/png', bodyBytes: 4096, cutBytes: 0, isBodyCut: false, hasBody: false }, null, [], true);
    await page.reload();
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();
    await expect(page.getByTestId('api-response-not-text')).toHaveText('image/png, 4 KB. This is not text, so it is not shown.');
    await expect(page.getByTestId('api-response-body')).toHaveCount(0);
});

test('the menu copies, downloads, copies as curl and deletes after a confirmation', async ({ yak, page }) => {
    // The page is served over plain http, where the browser has no clipboard: this one keeps what is written.
    await page.addInitScript(() => {
        let text = '';
        Object.defineProperty(navigator, 'clipboard', { value: { writeText: async (written: string) => void (text = written), readText: async () => text } });
    });
    yak.answer('DELETE', `${list}/apireq01`, { status: 204 });
    await openRequests(yak, page);
    const menu = () => page.getByRole('button', { name: 'Response actions' }).click();

    await menu();
    await page.getByRole('menuitem', { name: 'Copy response' }).click();
    expect(await page.evaluate(() => navigator.clipboard.readText())).toContain('formatted_address');

    await menu();
    const download = page.waitForEvent('download');
    await page.getByRole('menuitem', { name: 'Download' }).click();
    expect((await download).suggestedFilename()).toBe('response.json');

    await menu();
    await page.getByRole('menuitem', { name: 'Copy as curl' }).click();
    await expect(page.getByText("Copied. Run it in this thread's Terminal.")).toBeVisible();
    const curl = await page.evaluate(() => navigator.clipboard.readText());
    expect(curl).toContain('http://localhost:3000/v2/geocode');
    expect(curl).toContain('"$API_KEY"');
    expect(curl).not.toMatch(/api_key=[^'"$]/);

    await menu();
    await page.getByRole('menuitem', { name: 'Delete request' }).click();
    expect(yak.sentTo('DELETE', `${list}/apireq01`)).toHaveLength(0);
    await page.getByRole('button', { name: 'Cancel' }).click();
    expect(yak.sentTo('DELETE', `${list}/apireq01`)).toHaveLength(0);

    await menu();
    await page.getByRole('menuitem', { name: 'Delete request' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete request' }).click();
    await yak.waitForSent('DELETE', `${list}/apireq01`);
});

test('the result is announced, and the response can be focused and scrolled with the keyboard', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    yak.answers[bodyOf('apireq01r')].body = lines(300);
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();

    await expect(page.getByTestId('api-response-announce')).toHaveText('200, 84 milliseconds');
    await expect(page.getByTestId('api-response-announce')).toHaveAttribute('aria-live', 'polite');

    const content = page.getByTestId('api-response-body').getByRole('textbox');
    await content.focus();
    await expect(content).toBeFocused();
    await page.keyboard.press('PageDown');
    await page.keyboard.press('ControlOrMeta+End');
    await expect(page.getByTestId('api-response-body').getByText('"row-299"')).toBeVisible();
});

test('Body and Headers are tabs, and the headers of the response are listed', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    yak.answers[bodyOf('apireq01r')].headers = [{ name: 'Content-Type', value: 'application/json' }, { name: 'X-Version', value: '2' }];
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();

    const tabs = page.getByRole('tablist', { name: 'Response parts' }).getByRole('tab');
    await expect(tabs).toHaveText(['Body', 'Headers']);
    await tabs.first().focus();
    await page.keyboard.press('ArrowRight');
    await expect(tabs.nth(1)).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByTestId('api-response-headers')).toContainText('X-Version');
    await expect(page.getByTestId('api-response-headers')).toContainText('2');
});
