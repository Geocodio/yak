import type { Page } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';
import { pickResponse, previewTab } from './helpers.ts';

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
        json: { id: 'apireq01', response: { id: query.response ?? 'apireq01r', method: 'GET', path: '/v1/orders', parameters: [{ name: 'q', value: 'widget', isOn: true }, { name: 'min_total', value: query.response === 'apireq01old' ? '0.3' : '0.8', isOn: true }], headers: [], body: '', keyLabel: 'Test key' } },
    }));
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();
    await expect(value(page, 'min_total')).toHaveValue('0.8');

    await pickResponse(page, 'apireq01old');
    await expect(page.getByTestId('api-response-body')).toContainText('older');
    await expect(value(page, 'min_total')).toHaveValue('0.3');

    await value(page, 'min_total').fill('0.9');
    await expect(page.getByLabel('Response shown')).toBeDisabled();
});

test('after an edit the response fades and says why', async ({ yak, page }) => {
    await openRequests(yak, page);
    await expect(note(page).getByText(sentences.edited)).toHaveCount(0);
    await expect(page.getByTestId('api-response-body')).toHaveCSS('opacity', '1');

    await value(page, 'min_total').fill('0.5');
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
    await expect(page.getByTestId('api-response-body')).toContainText('order_number');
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
    // The language of the body colors the diff as it does the Body tab.
    await expect(compare.locator('.cm-line span[class*="ͼ"]').first()).toBeVisible();
    await expect(page.getByTestId('api-compare-title')).toContainText('422');
    await expect(page.getByTestId('api-compare-title')).toContainText('120 ms');
    await expect(page.getByTestId('api-compare-title')).toContainText('200');
    await expect(page.getByTestId('api-compare-title')).toContainText('84 ms');

    await page.getByLabel('Compare with').click();
    await page.getByRole('option', { name: /500/ }).click();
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
    expect(await page.evaluate(() => navigator.clipboard.readText())).toContain('order_number');

    await menu();
    const download = page.waitForEvent('download');
    await page.getByRole('menuitem', { name: 'Download' }).click();
    expect((await download).suggestedFilename()).toBe('response.json');

    await menu();
    await page.getByRole('menuitem', { name: 'Copy as curl' }).click();
    await expect(page.getByText("Copied. Run it in this thread's Terminal.")).toBeVisible();
    const curl = await page.evaluate(() => navigator.clipboard.readText());
    expect(curl).toContain('http://localhost:3000/v1/orders');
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

test('a result that a send brings is announced, and picking another response is not', async ({ yak, page }) => {
    await openRequests(yak, page);
    const region = page.getByTestId('api-response-announce');
    await expect(region).toHaveAttribute('aria-live', 'polite');
    await expect(region).toHaveText('');

    yak.answer('POST', list, ({ body }) => {
        addResponse(yak, 'apireq01', 'apireq01sent', { status: 201, createdAt: '2026-03-02T10:00:00+00:00' }, '{"results":[]}', [], true);
        yak.answers[`${list}/apireq01`] = { id: 'apireq01', response: { id: 'apireq01sent', method: 'GET', path: '/v1/orders', parameters: body.parameters, headers: [], body: '', keyLabel: body.keyLabel } };
        const request = (yak.answers[list].requests as Json[]).find((candidate) => candidate.id === 'apireq01');

        return { status: 201, json: request.responses[0] };
    });
    await value(page, 'min_total').fill('0.5');
    await page.getByTestId('api-send').click();
    await expect(region).toHaveText('201, 84 milliseconds');

    await pickResponse(page, 'apireq01r');
    await expect(page.getByTestId('api-response-status')).toContainText('200');
    await expect(region).toHaveText('201, 84 milliseconds');
});

test('a response that is still sending is announced when the refresh brings its answer, and others are not', async ({ yak, page }) => {
    await openRequests(yak, page);
    const region = page.getByTestId('api-response-announce');
    yak.answer('POST', list, ({ body }) => {
        addResponse(yak, 'apireq01', 'apireq01sent', { state: 'sending', status: null, durationMs: null, finishedAt: null, hasBody: false, createdAt: '2026-03-02T10:00:00+00:00' }, null, [], true);
        yak.answers[`${list}/apireq01`] = { id: 'apireq01', response: { id: 'apireq01sent', method: 'GET', path: '/v1/orders', parameters: body.parameters, headers: [], body: '', keyLabel: body.keyLabel } };
        const request = (yak.answers[list].requests as Json[]).find((candidate) => candidate.id === 'apireq01');

        return { status: 201, json: request.responses[0] };
    });
    await value(page, 'min_total').fill('0.5');
    await page.getByTestId('api-send').click();
    await expect(page.getByTestId('api-response-status')).toContainText('Sending');
    await expect(region).toHaveText('');

    // A response that another person sent finishes first: it stays silent.
    addResponse(yak, 'apireq01', 'apireq01other', { state: 'answered', status: 500, durationMs: 10, sentBy: 'person', createdAt: '2026-03-02T10:00:01+00:00' }, '{}', [], true);
    yak.append('api_requests.changed', {});
    await page.getByLabel('Response shown').click();
    await expect(page.getByTestId(/^api-response-option-/)).toHaveCount(3);
    await page.keyboard.press('Escape');
    await expect(region).toHaveText('');

    Object.assign((yak.answers[list].requests as Json[]).find((candidate) => candidate.id === 'apireq01').responses.find((response: Json) => response.id === 'apireq01sent'), { state: 'answered', status: 422, durationMs: 84, hasBody: true });
    yak.append('api_requests.changed', {});
    await expect(region).toHaveText('422, 84 milliseconds');

    await pickResponse(page, 'apireq01r');
    await expect(region).toHaveText('422, 84 milliseconds');
});

test('the response can be focused and scrolled with the keyboard', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    yak.answers[bodyOf('apireq01r')].body = lines(300);
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();

    // The viewer is there before its text: End in an empty viewer goes nowhere.
    await expect(page.getByTestId('api-response-body')).toContainText('"row-0"');
    const content = page.getByTestId('api-response-body').getByRole('textbox');
    await content.focus();
    await expect(content).toBeFocused();
    await page.keyboard.press('PageDown');
    await page.keyboard.press('ControlOrMeta+End');
    await expect(page.getByTestId('api-response-body').getByText('"row-299"')).toBeVisible();
});

test('a body that fails to load says so and Retry reads it again', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    let isFailing = true;
    yak.answer('GET', bodyOf('apireq01r'), () => (isFailing ? { status: 500, json: { message: 'No' } } : { json: { id: 'apireq01r', body: '{"back":true}', headers: [], contentType: 'application/json', bodyBytes: 13, cutBytes: 0, isBodyCut: false } }));
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();

    await expect(page.getByTestId('api-response-load-failed')).toContainText('The response could not be loaded.');
    isFailing = false;
    await page.getByRole('button', { name: 'Retry' }).click();
    await expect(page.getByTestId('api-response-body')).toContainText('back');
    await expect(page.getByTestId('api-response-load-failed')).toHaveCount(0);
});

test('a response with a cut body is never called the same as before', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    const request = (yak.answers[list].requests as Json[]).find((candidate) => candidate.id === 'apireq01');
    request.responses[0].codeFingerprint = 'tree-b';
    request.responses[0].isBodyCut = true;
    yak.answers[list].threadFingerprint = 'tree-b';
    addResponse(yak, 'apireq01', 'apireq01old', { codeFingerprint: 'tree-a' }, yak.answers[bodyOf('apireq01r')].body);
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();
    await expect(page.getByTestId('api-response-body')).toContainText('order_number');
    await expect(page.getByText(sentences.same)).toHaveCount(0);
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

test('Compare says it is reading, and says when the other response could not be loaded, with Retry', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    addResponse(yak, 'apireq01', 'apireq01old', { status: 422, durationMs: 120, createdAt: '2026-03-02T09:00:00+00:00' }, '{"was":"before"}');
    const stored = yak.answers[bodyOf('apireq01old')];
    let isFailing = true;
    yak.answer('GET', bodyOf('apireq01old'), () => (isFailing ? { status: 500, json: {} } : { json: stored }));
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();

    await page.getByRole('button', { name: 'Compare', exact: true }).click();
    await expect(page.getByTestId('api-compare-status')).toContainText('The responses could not be loaded.');

    isFailing = false;
    await page.getByRole('button', { name: 'Retry' }).click();
    await expect(page.getByTestId('api-compare-body')).toBeVisible();
});

test('the status slot and the menu of responses say what happened and when', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    addResponse(yak, 'apireq01', 'apireq01failed', { state: 'failed', status: null, durationMs: null, hasBody: false, bodyBytes: 0, error: 'The request failed.', errorKind: null, createdAt: '2026-03-02T10:00:00+00:00' }, null, [], true);
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-request-item-apireq01').click();

    await expect(page.getByTestId('api-response-status')).toHaveText('Failed');
    await page.getByLabel('Response shown').click();
    const option = page.getByTestId(/^api-response-option-/).first();
    await expect(option).toContainText('Failed');
    await expect(option).toContainText(/\d+:\d{2}\s?[AP]M/);
});
