import { expect, test, type Yak } from '../support/yak.ts';
import { phone } from '../phone/helpers.ts';

/* The card of the API requests Claude kept in a turn. The server is the saved page `thread/api-requests`, which has the requests apireq01 to apireq04; the thread's one list of missing requests answers `gone01`. */
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Json = any;

const line = (requestId: string, name: string, extra: Json = {}): Json => ({
    requestId,
    responseId: `${requestId}r`,
    name,
    app: 'default',
    method: 'GET',
    path: '/v1/orders',
    expectedStatus: 200,
    status: 200,
    state: 'answered',
    comparison: null,
    earlierResponseId: null,
    shows: [],
    codeFingerprint: 'abc',
    ...extra,
});

/** The server names the requests of the cards that the thread no longer has. */
const answerMissing = (yak: Yak): void => yak.answer('GET', '/threads/thread01/api-requests-missing', { json: { missing: ['gone01'] } });

const card = (lines: Json[], extra: Json = {}): Json => ({ turnId: 7, lines, fingerprint: 'abc', isStale: false, ...extra });

/** The request apireq01 gets two earlier responses, `apireq01e` just before the shown one and `apireq01f` before that. */
function giveEarlierResponses(yak: Yak): void {
    const request = (yak.answers['/threads/thread01/api-requests'].requests as Json[]).find((candidate) => candidate.id === 'apireq01');

    for (const [id, createdAt] of [['apireq01e', '2026-03-01T10:00:00+00:00'], ['apireq01f', '2026-02-28T10:00:00+00:00']]) {
        request.responses.push({ ...structuredClone(request.responses[0]), id, createdAt });
        yak.answers[`/threads/thread01/api-responses/${id}`] = { ...yak.answers['/threads/thread01/api-responses/apireq01r'], id };
    }
}

test('lists the requests with their status, the difference, the shown values and the sentence about the change', async ({ yak, page }) => {
    await yak.open('thread/api-requests');
    answerMissing(yak);
    yak.append('api_requests.card', card([
        line('apireq01', 'Lists large orders', { comparison: 'changed', earlierResponseId: 'apireq01e', shows: [{ path: 'data.0.status', value: 'shipped', isUnknown: false }, { path: 'data.0.total', value: null, isUnknown: false }] }),
        line('apireq02', 'Refuses a bad total', { expectedStatus: 422 }),
        line('gone01', 'Removed request'),
    ]));

    const cardBox = page.getByTestId('api-requests-card');
    await expect(cardBox.getByTestId('api-requests-title')).toHaveText('3 API requests');
    await expect(cardBox.getByTestId('api-requests-summary')).toHaveText('1 did not give the expected status');
    await expect(cardBox.getByTestId('api-requests-difference')).toHaveText('Expected 422, got 200');
    await expect(cardBox.getByTestId('api-requests-shown').first()).toHaveText('status: shipped');
    await expect(cardBox.getByTestId('api-requests-shown').nth(1)).toHaveText('data.0.total is not in the response');
    await expect(cardBox.getByTestId('api-requests-compare')).toHaveText('The response changed');
    await expect(cardBox.getByRole('img', { name: 'As expected', exact: true })).toHaveCount(2);
    await expect(cardBox.getByRole('img', { name: 'Not as expected', exact: true })).toHaveCount(1);
});

test('a later card of the turn replaces the first, and a send before the last code change says so', async ({ yak, page }) => {
    await yak.open('thread/api-requests');
    answerMissing(yak);
    yak.append('api_requests.card', card([line('apireq01', 'Lists large orders')]));
    await expect(page.getByTestId('api-requests-title')).toHaveText('1 API request');
    await expect(page.getByTestId('api-requests-summary')).toHaveText('All gave the expected status');

    yak.append('api_requests.card', card([line('apireq01', 'Lists large orders'), line('apireq02', 'Refuses a bad total')], { fingerprint: 'def', isStale: true }));

    await expect(page.getByTestId('api-requests-card')).toHaveCount(1);
    await expect(page.getByTestId('api-requests-title')).toHaveText('2 API requests');
    await expect(page.getByTestId('api-requests-summary')).toHaveText('Sent before the last code change');
});

test('a click opens Preview on Requests with that request, and the line about the change opens Compare', async ({ yak, page }) => {
    await yak.open('thread/api-requests');
    giveEarlierResponses(yak);
    answerMissing(yak);
    yak.append('api_requests.card', card([line('apireq01', 'Lists large orders', { comparison: 'changed', earlierResponseId: 'apireq01f' }), line('apireq02', 'Refuses a bad total')]));

    await page.getByTestId('api-requests-line-apireq02').getByRole('button').click();
    await expect(page.getByTestId('api-requests-view')).toBeVisible();
    await expect(page.getByTestId('api-request-item-apireq02')).toHaveAttribute('aria-current', 'true');

    await page.getByTestId('api-requests-compare').click();
    await expect(page.getByTestId('api-request-item-apireq01')).toHaveAttribute('aria-current', 'true');
    await expect(page.getByTestId('api-compare')).toBeVisible();
    const chosenAt = await page.evaluate(() => new Date('2026-02-28T10:00:00+00:00').toLocaleString());
    await expect(page.getByLabel('Compare with')).toContainText(chosenAt);
});

test('a line of another app opens that app\'s Requests', async ({ yak, page }) => {
    await yak.open('thread/api-requests', (props) => {
        const second = { name: 'storefront', url: 'https://t-acmeapp01.yak.example.com/', path: '/', isDefault: false, hasApi: true };
        props.thread.preview.apps.push(second);
        props.thread.preview.targets[0].apps.push(second);
    });
    answerMissing(yak);
    const list = '/threads/thread01/api-requests';
    const storefront = { ...structuredClone(yak.answers[list].requests[0]), id: 'store001', app: 'storefront', name: 'Lists storefront orders' };
    storefront.responses = storefront.responses.map((response: Json) => ({ ...response, id: 'store001r', requestId: 'store001' }));
    yak.answers['/threads/thread01/api-requests/store001'] = { ...structuredClone(yak.answers['/threads/thread01/api-requests/apireq01']), id: 'store001' };
    yak.answers['/threads/thread01/api-responses/store001r'] = structuredClone(yak.answers['/threads/thread01/api-responses/apireq01r']);
    yak.answer('GET', list, ({ query }) => ({ json: query.app === 'storefront' ? { ...yak.answers[list], requests: [storefront] } : yak.answers[list] }));
    yak.append('api_requests.card', card([line('store001', 'Lists storefront orders', { app: 'storefront' })]));

    await page.getByTestId('api-requests-line-store001').getByRole('button').click();
    await expect(page.getByTestId('api-requests-view')).toBeVisible();
    await expect(page.getByTestId('api-request-item-store001')).toHaveAttribute('aria-current', 'true');
});

test('a deleted request keeps its line, without a link', async ({ yak, page }) => {
    await yak.open('thread/api-requests');
    answerMissing(yak);
    yak.append('api_requests.card', card([line('gone01', 'Removed request')]));

    const row = page.getByTestId('api-requests-line-gone01');
    await expect(row).toHaveAttribute('data-deleted', 'true');
    await expect(row).toContainText('Removed request');
    await expect(row).toContainText('This request was deleted.');
    await expect(row.getByRole('button')).toHaveCount(0);
});

test.describe('on a phone', () => {
    test.use(phone);

    test('a click opens Preview on Requests', async ({ yak, page }) => {
        await yak.open('thread/api-requests');
        answerMissing(yak);
        yak.append('api_requests.card', card([line('apireq01', 'Lists large orders')]));

        await page.getByTestId('api-requests-line-apireq01').getByRole('button').click();
        await expect(page.getByTestId('api-requests-view')).toBeVisible();
        await expect(page.getByTestId('api-request-menu')).toContainText('Lists large orders');
    });
});
