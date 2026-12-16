import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Page } from 'playwright/test';
import { expect, priya, test, type Yak } from '../support/yak.ts';
import { choose, pickResponse, previewTab } from './helpers.ts';

/* The request client of the Preview panel: the list of requests and the editor. The server is the saved page `thread/api-requests`. */
const list = '/threads/thread01/api-requests';
const endpointsAnswer = '/threads/thread01/api-endpoints';
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Json = any;

/** The server's answer to a send: it makes the request the way the app does, with its own copy of a changed request of Yak. */
function answerSends(yak: Yak, answered: { status: number; body: string } = { status: 200, body: '{"results":[]}' }): void {
    yak.answer('POST', list, ({ body }) => {
        const answers = yak.answers;
        const requests = answers[list].requests as Json[];
        const source = requests.find((request) => request.id === body.requestId);
        const id = `apireq${String(requests.length + 1).padStart(2, '0')}`;
        const names = (body.parameters as { name: string; value: string; isOn: boolean }[]).filter((row) => row.isOn && row.name !== 'q').map((row) => `${row.name} ${row.value}`);
        const response = {
            id: `${id}r`, requestId: id, state: 'answered', sentBy: 'person', sentByUser: { id: 1, name: 'Jane Cooper' }, method: body.method, path: body.path, keyLabel: body.keyLabel, expectedStatus: null,
            status: answered.status, contentType: 'application/json', durationMs: 79, bodyBytes: answered.body.length, cutBytes: 0, isBodyCut: false, hasBody: true, error: null, codeFingerprint: null,
            sentAt: '2026-03-02T09:31:00+00:00', finishedAt: '2026-03-02T09:31:00+00:00', createdAt: '2026-03-02T09:31:00+00:00',
        };
        const isOwn = source?.createdByUser?.id === 1;
        if (isOwn) {
            source.responses.unshift({ ...response, requestId: source.id });
        } else {
            requests.unshift({ id, app: 'default', name: [body.path, ...names].join(', '), method: body.method, path: body.path, createdBy: 'person', createdByUser: { id: 1, name: 'Jane Cooper' }, sourceRequestId: source?.id ?? null, sourceName: source?.name ?? null, createdAt: response.createdAt, responses: [response] });
        }
        const target = isOwn ? source.id : id;
        answers[`${list}/${target}`] = { id: target, response: { id: response.id, method: body.method, path: body.path, parameters: body.parameters, headers: body.headers, body: body.body, keyLabel: body.keyLabel } };
        answers[`/threads/thread01/api-responses/${response.id}`] = { id: response.id, body: answered.body, headers: [], contentType: 'application/json', bodyBytes: answered.body.length, cutBytes: 0, isBodyCut: false };

        return { status: 201, json: { ...response, requestId: target } };
    });
}

async function openRequests(yak: Yak, page: Page, change?: (props: Json) => void): Promise<void> {
    await yak.open('thread/api-requests', change, previewTab);
    await page.getByTestId('preview-view-requests').click();
    await expect(page.getByTestId('api-requests-view')).toBeVisible();
}

const item = (page: Page, id: string) => page.getByTestId(`api-request-item-${id}`);
const value = (page: Page, name: string) => page.getByLabel(`${name} value`, { exact: true });

/** Opens "Lists large orders" and sets min_total to 0.5. */
async function changeMinimumTotal(page: Page): Promise<void> {
    await item(page, 'apireq01').click();
    await expect(value(page, 'min_total')).toHaveValue('0.8');
    await value(page, 'min_total').fill('0.5');
}

test('the switch opens Requests, a reload keeps it, and the sandbox is not woken', async ({ yak, page }) => {
    await openRequests(yak, page);
    await expect(page).toHaveURL(/view=requests/);
    await expect(item(page, 'apireq01')).toBeVisible();

    const before = yak.sent.length;
    await page.reload();
    await expect(page.getByTestId('api-requests-view')).toBeVisible();
    await expect(page.getByTestId('preview-view-requests')).toHaveAttribute('aria-pressed', 'true');
    await expect(item(page, 'apireq01')).toBeVisible();
    expect(yak.sent.slice(before).filter((sent) => /\/preview\/(warm|status|heartbeat)$/.test(sent.path))).toEqual([]);

    await page.getByTestId('preview-view-page').click();
    await expect(page.getByTestId('api-requests-view')).toHaveCount(0);
    await expect(page).not.toHaveURL(/view=requests/);
});

test('an edit marks the request, a copy is made when it is sent, and Discard restores', async ({ yak, page }) => {
    answerSends(yak);
    await openRequests(yak, page);
    await changeMinimumTotal(page);

    await expect(item(page, 'apireq01').getByRole('img', { name: 'Changed, not sent' })).toBeVisible();
    await expect(page.getByText("Sending this makes your own copy. Yak's request stays as it was.")).toBeVisible();

    await page.getByRole('button', { name: 'Discard changes' }).click();
    await expect(value(page, 'min_total')).toHaveValue('0.8');
    await expect(item(page, 'apireq01').getByRole('img', { name: 'Changed, not sent' })).toHaveCount(0);

    await value(page, 'min_total').fill('0.5');
    await page.getByTestId('api-send').dblclick();

    await expect.poll(() => yak.sentTo('POST', list).length).toBe(1);
    const sent = yak.sentTo('POST', list)[0].body;
    expect(sent).toMatchObject({ requestId: 'apireq01', app: 'default', method: 'GET', path: '/v1/orders', keyLabel: 'Test key' });
    expect(sent.clientKey).toMatch(/^[0-9a-f-]{36}$/);
    expect(sent.parameters).toEqual([{ name: 'q', value: 'blue widget', isOn: true }, { name: 'min_total', value: '0.5', isOn: true }]);

    const copy = page.getByTestId('api-request-group-you').getByRole('button', { name: /min_total 0\.5/ });
    await expect(copy).toBeVisible();
    await expect(page.getByTestId('api-request-origin')).toContainText('Changed from');
    await expect(page.getByTestId('api-source-link')).toHaveText('Lists large orders');
    await expect(page.getByTestId('api-response-status')).toContainText('200');
    await expect(page.getByTestId('api-response-body')).toContainText('results');

    await page.getByTestId('api-source-link').click();
    await expect(value(page, 'min_total')).toHaveValue('0.8');
    expect(yak.sentTo('POST', list)).toHaveLength(1);
});

test('a new request starts on the path, offers changed endpoints first and fills the parameters', async ({ yak, page }) => {
    await openRequests(yak, page);
    await page.getByTestId('api-new-request').click();

    await expect(page.getByLabel('Path', { exact: true })).toBeFocused();
    const suggestions = page.getByTestId('api-endpoint-suggestions').getByRole('button');
    await expect(suggestions.first()).toContainText('GET /v1/orders');
    await expect(suggestions.nth(1)).toContainText('POST /v1/orders');
    await expect(suggestions.first()).toContainText('Changed in this thread');

    await suggestions.first().click();
    await expect(page.getByLabel('Path', { exact: true })).toHaveValue('/v1/orders');
    // The required parameter and the one that this thread changed are rows already; the others are behind Add parameter.
    await expect(value(page, 'q')).toBeVisible();
    await expect(value(page, 'min_total')).toBeVisible();
    await expect(value(page, 'limit')).toHaveCount(0);

    await page.getByTestId('api-add-parameter').click();
    await page.getByRole('button', { name: /^limit/ }).click();
    await expect(value(page, 'limit')).toBeVisible();

    await page.getByLabel('Path', { exact: true }).fill('/v2/foo');
    await expect(page.getByText('No endpoint named /v2/foo. It will be sent as typed.')).toBeVisible();
});

test('without an OpenAPI file the panel says so and offers to ask Yak', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    yak.answers[endpointsAnswer] = { state: 'none', file: null, error: null, isCut: false, endpoints: [] };
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-new-request').click();

    await expect(page.getByText('No OpenAPI file on this branch, so there are no suggestions.')).toBeVisible();
    await page.getByRole('button', { name: 'Ask Yak to add it' }).click();
    // The message waits in the composer for the person to send; nothing goes to the server.
    await expect(page.getByTestId('thread-composer-input')).toHaveValue(/OpenAPI/);
    expect(yak.sentTo('POST', '/threads/thread01/messages')).toHaveLength(0);
});

test('a list parameter is a multi-select with search that the keyboard can drive', async ({ yak, page }) => {
    answerSends(yak);
    await openRequests(yak, page);
    await item(page, 'apireq02').click();
    await page.getByTestId('api-add-parameter').click();
    await page.getByRole('button', { name: /^fields/ }).click();

    await page.getByTestId('api-list-toggle-fields').click();
    const search = page.getByLabel('Search fields');
    await search.fill('colo');
    const options = page.getByTestId('api-list-options');
    await expect(options.getByRole('checkbox')).toHaveCount(3);
    await expect(options.getByRole('checkbox', { name: 'color_family' })).toBeVisible();
    await expect(options.getByRole('checkbox', { name: 'material' })).toHaveCount(0);

    await page.getByRole('checkbox', { name: 'color_family' }).focus();
    await page.keyboard.press('Space');
    await search.fill('size');
    await page.getByRole('checkbox', { name: 'size', exact: true }).focus();
    await page.keyboard.press('Space');

    await page.getByTestId('api-send').click();
    await expect.poll(() => yak.sentTo('POST', list).length).toBe(1);
    expect(yak.sentTo('POST', list)[0].body.parameters).toContainEqual({ name: 'fields', value: 'color_family,size', isOn: true });
});

test('a body offers its named examples, an upload-only endpoint says so, and older versions use the hints of the file', async ({ yak, page }) => {
    await openRequests(yak, page);
    await page.getByTestId('api-new-request').click();
    await page.getByLabel('Path', { exact: true }).fill('/v1/orders');
    await choose(page, 'Method', 'POST');
    await page.getByTestId('api-tab-body').click();

    const examples = page.getByLabel('Example', { exact: true });
    await examples.click();
    await expect(page.getByRole('option')).toHaveText(['Two orders', 'One order']);
    await page.keyboard.press('Escape');
    const body = page.getByRole('textbox', { name: 'Body', exact: true });
    await expect(body).toContainText('red widget');
    await choose(page, 'Example', 'One order');
    await expect(body).toContainText('blue widget');
    await expect(body).not.toContainText('red widget');
    await expect(body).not.toContainText('red widget');

    await page.getByLabel('Path', { exact: true }).fill('/v1/orders/upload');
    await choose(page, 'Method', 'POST');
    await expect(page.getByTestId('api-upload-only')).toBeVisible();

    await page.getByLabel('Path', { exact: true }).fill('/v1.1/search');
    await choose(page, 'Method', 'GET');
    await expect(page.getByText('Hints are from v1.2.')).toBeVisible();
});

test('two keys are listed with No key, and Make new keys sends nothing', async ({ yak, page }) => {
    await openRequests(yak, page);
    await item(page, 'apireq01').click();
    await page.getByTestId('api-tab-headers').click();

    const key = page.getByLabel('API key', { exact: true });
    await key.click();
    await expect(page.getByRole('option')).toHaveText(['Test key', 'Admin key', 'No key']);
    await page.keyboard.press('Escape');
    await page.getByRole('button', { name: 'Make new keys' }).click();
    await yak.waitForSent('POST', '/threads/thread01/api-test-keys/reset');
    expect(yak.sentTo('POST', list)).toHaveLength(0);
});

test('a query string typed key by key becomes parameter rows when the field loses focus, and a pasted one too', async ({ yak, page }) => {
    await openRequests(yak, page);
    await page.getByTestId('api-new-request').click();
    const path = page.getByLabel('Path', { exact: true });
    await path.pressSequentially('/v1/orders?status=open');
    await expect(path).toHaveValue('/v1/orders?status=open');

    await page.getByLabel('Method', { exact: true }).focus();
    await expect(path).toHaveValue('/v1/orders');
    await expect(page.getByLabel('status value', { exact: true })).toHaveValue('open');

    // A pasted text arrives whole, as fill does.
    await path.fill('/v1/orders?limit=2');
    await page.getByLabel('Method', { exact: true }).focus();
    await expect(path).toHaveValue('/v1/orders');
    await expect(value(page, 'limit')).toHaveValue('2');
});

test('a pasted curl command fills the request and names the host it dropped', async ({ yak, page }) => {
    await openRequests(yak, page);
    await page.getByTestId('api-new-request').click();
    const path = page.getByLabel('Path', { exact: true });
    await path.focus();
    await path.evaluate((input) => {
        const data = new DataTransfer();
        data.setData('text/plain', "curl 'https://api.acme.example/v1/orders?q=Main+St&limit=2' -H 'Accept: application/json'");
        input.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
    });

    await expect(path).toHaveValue('/v1/orders');
    await expect(value(page, 'q')).toHaveValue('Main St');
    await expect(value(page, 'limit')).toHaveValue('2');
    await expect(page.getByText("Sent to this thread's app instead of api.acme.example.")).toBeVisible();
});

test('Enter in a field sends, and so does Cmd+Enter in the body', async ({ yak, page }) => {
    answerSends(yak);
    await openRequests(yak, page);
    await item(page, 'apireq01').click();
    await value(page, 'min_total').fill('0.6');
    await value(page, 'min_total').press('Enter');
    await expect.poll(() => yak.sentTo('POST', list).length).toBe(1);

    await page.getByTestId('api-new-request').click();
    await page.getByLabel('Path', { exact: true }).fill('/v1/orders');
    await choose(page, 'Method', 'POST');
    await page.getByTestId('api-tab-body').click();
    await page.getByRole('textbox', { name: 'Body', exact: true }).fill('["a"]');
    await page.getByRole('textbox', { name: 'Body', exact: true }).press('Meta+Enter');
    await expect.poll(() => yak.sentTo('POST', list).length).toBe(2);
    expect(yak.sentTo('POST', list)[1].body.body).toBe('["a"]');
});

test('invalid JSON warns and still sends, and an empty path parameter blocks the send', async ({ yak, page }) => {
    answerSends(yak);
    await openRequests(yak, page);
    await page.getByTestId('api-new-request').click();
    await page.getByLabel('Path', { exact: true }).fill('/v1/orders');
    await choose(page, 'Method', 'POST');
    await page.getByTestId('api-tab-body').click();
    await page.getByRole('textbox', { name: 'Body', exact: true }).fill('{"a":');
    await expect(page.getByText('This is not valid JSON. You can still send it.')).toBeVisible();
    await page.getByTestId('api-send').click();
    await expect.poll(() => yak.sentTo('POST', list).length).toBe(1);

    await page.getByTestId('api-new-request').click();
    await page.getByLabel('Path', { exact: true }).fill('/v1/customers/{id}');
    await page.getByTestId('api-send').click();
    await expect(page.getByText('Fill in id.')).toBeVisible();
    expect(yak.sentTo('POST', list)).toHaveLength(1);

    await value(page, 'id').fill('42');
    await page.getByTestId('api-send').click();
    await expect.poll(() => yak.sentTo('POST', list).length).toBe(2);
    expect(yak.sentTo('POST', list)[1].body.path).toBe('/v1/customers/42');
});

test('a live change keeps what is typed, the focus and the selection, and shows the new row', async ({ yak, page }) => {
    await openRequests(yak, page);
    await item(page, 'apireq01').click();
    const field = value(page, 'min_total');
    await field.fill('0.55');
    await field.evaluate((input: HTMLInputElement) => input.setSelectionRange(1, 3));

    const requests = yak.answers[list].requests as Json[];
    requests.unshift({ ...structuredClone(requests[0]), id: 'apireq09', name: 'Sent while typing', responses: [] });
    yak.append('api_requests.changed', {});

    await expect(item(page, 'apireq09')).toBeVisible();
    await expect(field).toHaveValue('0.55');
    await expect(field).toBeFocused();
    expect(await field.evaluate((input: HTMLInputElement) => [input.selectionStart, input.selectionEnd])).toEqual([1, 3]);
});

test('a request that a second person sent is under their name', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    const requests = yak.answers[list].requests as Json[];
    requests.unshift({ ...structuredClone(requests[0]), id: 'apireq08', name: "Priya's check", createdBy: 'person', createdByUser: priya, responses: [] });
    await page.getByTestId('preview-view-requests').click();

    await expect(page.getByTestId('api-request-group-2')).toContainText('Sent by Priya Shah');
    await expect(page.getByTestId('api-request-group-2').getByRole('button', { name: /Priya's check/ })).toBeVisible();
});

const axe = readFileSync(join(import.meta.dirname, '../../../vendor/pestphp/pest-plugin-browser/resources/js/axe.min.js'), 'utf8');

/** The serious accessibility faults of the open page; the contrast rule is off like in every-page.test.ts. */
async function seriousFaults(page: Page): Promise<string[]> {
    await page.evaluate(axe);

    return page.evaluate(async () => {
        const { violations } = await (window as unknown as { axe: { run: (root: Document, options: object) => Promise<{ violations: { id: string; impact: string; nodes: { target: string[] }[] }[] }> } }).axe.run(document, { rules: { 'color-contrast': { enabled: false } } });

        return violations.filter(({ impact }) => ['serious', 'critical'].includes(impact)).map(({ id, nodes }) => `${id}: ${nodes.slice(0, 3).map(({ target }) => target.join(' ')).join(' | ')}`);
    });
}

test('the Requests view has no serious accessibility fault, with every tab open, in light and dark', async ({ yak, page }) => {
    await openRequests(yak, page);
    await item(page, 'apireq01').click();
    await expect(page.getByTestId('api-response-body')).toContainText('results');

    for (const scheme of ['light', 'dark'] as const) {
        await page.emulateMedia({ colorScheme: scheme });
        for (const tab of ['parameters', 'headers', 'body']) {
            await page.getByTestId(`api-tab-${tab}`).click();
            expect(await seriousFaults(page)).toEqual([]);
        }
    }

    await page.getByTestId('api-new-request').click();
    expect(await seriousFaults(page)).toEqual([]);
});

test('a new request takes the body of its endpoint only when the method is the endpoint\'s', async ({ yak, page }) => {
    await openRequests(yak, page);
    await page.getByTestId('api-new-request').click();
    await page.getByLabel('Path', { exact: true }).fill('/v1/orders/import');
    await page.getByTestId('api-tab-body').click();
    await expect(page.getByRole('textbox', { name: 'Body', exact: true })).not.toContainText('widget');

    await choose(page, 'Method', 'POST');
    await expect(page.getByRole('textbox', { name: 'Body', exact: true })).toContainText('widget');
});

test('Enter in the name of a request renames it and sends nothing', async ({ yak, page }) => {
    answerSends(yak);
    await openRequests(yak, page);
    await changeMinimumTotal(page);
    await page.getByTestId('api-send').click();
    const name = page.getByLabel('Request name', { exact: true });
    await expect(name).toBeVisible();

    await name.fill('Half total');
    await name.press('Enter');

    const renamed = await yak.waitForSent('PATCH', /\/threads\/thread01\/api-requests\/apireq05$/);
    expect(renamed.body).toEqual({ name: 'Half total' });
    expect(yak.sentTo('POST', list)).toHaveLength(1);
});

test('the parts of a request are tabs that the arrow keys move between', async ({ yak, page }) => {
    await openRequests(yak, page);
    await item(page, 'apireq01').click();
    const tabs = page.getByRole('tablist', { name: 'Request parts' }).getByRole('tab');
    await expect(tabs).toHaveText(['Parameters', /^Headers and key/, 'Body']);
    await expect(tabs.first()).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByRole('tabpanel', { name: 'Parameters' })).toBeVisible();

    await tabs.first().focus();
    await page.keyboard.press('ArrowRight');
    await expect(tabs.nth(1)).toBeFocused();
    await expect(tabs.nth(1)).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByLabel('API key', { exact: true })).toBeVisible();
    await page.keyboard.press('ArrowLeft');
    await expect(tabs.first()).toHaveAttribute('aria-selected', 'true');
    await page.keyboard.press('ArrowLeft');
    await expect(tabs.nth(2)).toHaveAttribute('aria-selected', 'true');
});

test('a row keeps its field when a row above it is removed', async ({ yak, page }) => {
    await openRequests(yak, page);
    await item(page, 'apireq01').click();
    const field = await value(page, 'min_total').elementHandle();

    await page.getByRole('button', { name: 'Remove q' }).click();
    await expect(value(page, 'q')).toHaveCount(0);
    expect(await field?.evaluate((element) => element.isConnected)).toBe(true);
    await expect(value(page, 'min_total')).toHaveValue('0.8');
});

test('a request cannot be edited before the request it was sent with has loaded', async ({ yak, page }) => {
    let release!: () => void;
    const gate = new Promise<void>((resolve) => (release = resolve));
    await yak.open('thread/api-requests', undefined, previewTab);
    yak.answer('GET', '/threads/thread01/api-requests/apireq04', async () => {
        await gate;

        return { json: yak.answers['/threads/thread01/api-requests/apireq04'] };
    });
    await page.getByTestId('preview-view-requests').click();

    await expect(page.getByLabel('Path', { exact: true })).toBeDisabled();
    expect(await page.evaluate(() => window.sessionStorage.getItem('yak.apiDrafts.thread01') ?? '{}')).toBe('{}');

    release();
    await expect(page.getByLabel('Path', { exact: true })).toBeEnabled();
});

test('an optional parameter that was only suggested is off until a value is typed into it', async ({ yak, page }) => {
    answerSends(yak);
    await openRequests(yak, page);
    await page.getByTestId('api-new-request').click();
    await page.getByTestId('api-endpoint-suggestions').getByRole('button').first().click();

    await expect(page.getByRole('checkbox', { name: 'Send min_total' })).not.toBeChecked();
    await expect(page.getByRole('checkbox', { name: 'Send q' })).toBeChecked();

    await value(page, 'min_total').fill('0.5');
    await expect(page.getByRole('checkbox', { name: 'Send min_total' })).toBeChecked();

    await value(page, 'q').fill('blue');
    await page.getByTestId('api-send').click();
    await expect.poll(() => yak.sentTo('POST', list).length).toBe(1);
    expect(yak.sentTo('POST', list)[0].body.parameters).toEqual([{ name: 'q', value: 'blue', isOn: true }, { name: 'min_total', value: '0.5', isOn: true }]);
});

test('Cmd+Enter waits for the exact request, and a failed read says so and can be retried', async ({ yak, page }) => {
    answerSends(yak);
    await yak.open('thread/api-requests', undefined, previewTab);
    const detailPath = `${list}/apireq04`;
    const detail = yak.answers[detailPath];
    let isFailing = true;
    yak.answer('GET', detailPath, () => (isFailing ? { status: 500, json: {} } : { json: detail }));
    await page.getByTestId('preview-view-requests').click();

    await expect(page.getByTestId('api-request-load-failed')).toHaveText('The request could not be loaded.Retry');
    await expect(page.getByLabel('Path', { exact: true })).toBeDisabled();
    await item(page, 'apireq04').press('Meta+Enter');
    expect(yak.sentTo('POST', list)).toHaveLength(0);

    isFailing = false;
    await page.getByRole('button', { name: 'Retry' }).click();
    await expect(page.getByLabel('Path', { exact: true })).toBeEnabled();
    await expect(page.getByTestId('api-request-load-failed')).toHaveCount(0);
});

test('endpoint suggestions arrive after a send woke the sandbox', async ({ yak, page }) => {
    await yak.open('thread/api-requests', undefined, previewTab);
    const ready = yak.answers[endpointsAnswer];
    yak.answers[endpointsAnswer] = { state: 'asleep', file: null, error: null, isCut: false, endpoints: [] };
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId('api-new-request').click();
    await expect(page.getByTestId('api-endpoint-suggestions').getByRole('button')).toHaveCount(0);

    yak.answers[endpointsAnswer] = ready;
    yak.append('api_requests.changed', {});
    await expect(page.getByTestId('api-endpoint-suggestions').getByRole('button').first()).toContainText('GET /v1/orders');
});
