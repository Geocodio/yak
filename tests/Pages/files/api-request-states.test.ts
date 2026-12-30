import type { Page } from 'playwright/test';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';
import { expectTouchTarget, phone } from '../phone/helpers.ts';
import { pickResponse, previewTab, showFromList } from './helpers.ts';

/* The waiting and failure states of the request client, one for each row of the spec's table, and the phone. The server is the saved page `thread/api-requests`. */
const list = '/threads/thread01/api-requests';
const bodyOf = (id: string) => `/threads/thread01/api-responses/${id}`;
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Json = any;

const requestOf = (yak: Yak, id: string): Json => (yak.answers[list].requests as Json[]).find((candidate) => candidate.id === id);

/** Changes the newest response of a request; `older` keeps the saved answer as an earlier response that can still be opened. */
function change(yak: Yak, requestId: string, response: Json, older = true): void {
    const request = requestOf(yak, requestId);
    const saved = request.responses[0];
    request.responses.unshift({ ...structuredClone(saved), id: `${requestId}new`, createdAt: '2026-03-02T10:00:00+00:00', ...response });
    if (!older) {
        request.responses = request.responses.slice(0, 1);
    }
}

async function open(yak: Yak, page: Page, requestId = 'apireq01', prepare?: (yak: Yak) => void, props?: (props: Json) => void): Promise<void> {
    await yak.open('thread/api-requests', props, previewTab);
    prepare?.(yak);
    await page.getByTestId('preview-view-requests').click();
    await page.getByTestId(`api-request-item-${requestId}`).click();
    await expect(page.getByTestId('api-response')).toBeVisible();
}

/** The earlier response can still be opened in every state. */
async function expectEarlierResponse(page: Page, requestId = 'apireq01'): Promise<void> {
    await pickResponse(page, `${requestId}r`);
    await expect(page.getByTestId('api-response-body')).toContainText(/results|error/);
}

const inState = (state: string, canRestore = false) => (props: Json): void => {
    props.thread.preview.state = state;
    props.thread.preview.targets[0].state = state;
    props.thread.preview.targets[0].canRestore = canRestore;
    props.thread.preview.canRestore = canRestore;
};

const cancelPath = (id: string) => `${bodyOf(id)}/cancel`;
const composer = (page: Page) => page.getByTestId('thread-composer-input');
const buttonsOf = (page: Page, names: string[]) => page.getByTestId('api-response').getByRole('button', { name: new RegExp(`^(${names.join('|')})$`) });

test('waking: the waiting sentence, the steps, Cancel request, and the earlier response stays readable', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'waking_sandbox', steps: [], log: [], error: null, url: null } });
    yak.answer('POST', cancelPath('apireq01new'), { json: {} });
    await open(yak, page, 'apireq01', () => change(yak, 'apireq01', { state: 'waiting', status: null, durationMs: null, hasBody: false, bodyBytes: 0, finishedAt: null, sentAt: null }));

    await expect(page.getByText('Waking your preview. Your request is sent when the app answers.')).toBeVisible();
    await expect(page.getByTestId('preview-progress-current')).toHaveText('Waking the sandbox');
    await page.getByRole('button', { name: 'Cancel request' }).click();
    await yak.waitForSent('POST', cancelPath('apireq01new'));
    await expectEarlierResponse(page);
});

test('queued: one plain line and Cancel request, no wake steps', async ({ yak, page }) => {
    yak.answer('POST', cancelPath('apireq01new'), { json: {} });
    await open(yak, page, 'apireq01', () => change(yak, 'apireq01', { state: 'queued', status: null, durationMs: null, hasBody: false, bodyBytes: 0, finishedAt: null, sentAt: null }));

    await expect(page.getByTestId('api-waiting')).toContainText('Waiting for the requests sent before it.');
    await expect(page.getByTestId('preview-progress')).toHaveCount(0);
    await expect(page.getByText(/free sandbox/)).toHaveCount(0);
    await page.getByRole('button', { name: 'Cancel request' }).click();
    await yak.waitForSent('POST', cancelPath('apireq01new'));
    await expectEarlierResponse(page);
});

test('no free sandbox: the thread waits for a slot and says so with the wake card', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'waiting_for_slot', steps: [], log: [], error: null, url: null } });
    await open(yak, page, 'apireq01', () => change(yak, 'apireq01', { state: 'waiting', status: null, durationMs: null, hasBody: false, bodyBytes: 0, finishedAt: null, sentAt: null }));

    await expect(page.getByTestId('api-waiting')).toHaveText('Waking your preview. Your request is sent when the app answers.');
    await expect(page.getByRole('button', { name: 'Cancel request' })).toBeVisible();
    await expectEarlierResponse(page);
});

test('canceled changing request keeps the sentence that the app may have done the work', async ({ yak, page }) => {
    await open(yak, page, 'apireq04', () => change(yak, 'apireq04', { state: 'canceled', status: null, durationMs: null, hasBody: false, bodyBytes: 0, error: 'Canceled. The app may still have done the work.', sentAt: '2026-03-02T09:50:00+00:00' }));

    await expect(page.getByText('Canceled. The app may still have done the work.', { exact: true })).toBeVisible();
});

test('sending: the elapsed time follows the clock, and Cancel stops it', async ({ yak, page }) => {
    yak.answer('POST', cancelPath('apireq01new'), { json: {} });
    await open(yak, page, 'apireq01', () => change(yak, 'apireq01', { state: 'sending', status: null, durationMs: null, hasBody: false, bodyBytes: 0, finishedAt: null, sentAt: savedPage('thread/api-requests').savedAt }));
    const sending = page.getByTestId('api-sending');
    await expect(sending).toContainText(/Sending, \d+ seconds?/);
    const before = Number((await sending.textContent())?.match(/(\d+) second/)?.[1]);
    await page.clock.fastForward(12_000);
    await expect.poll(async () => Number((await sending.textContent())?.match(/(\d+) second/)?.[1])).toBeGreaterThanOrEqual(before + 12);

    await page.getByRole('button', { name: 'Cancel', exact: true }).click();
    await yak.waitForSent('POST', cancelPath('apireq01new'));
    await expectEarlierResponse(page);
});

test('the app answered 500 or higher: the response as usual, and Ask Yak why fills the composer and sends nothing', async ({ yak, page }) => {
    await open(yak, page, 'apireq01', () => {
        change(yak, 'apireq01', { status: 503, durationMs: 120, sentAt: '2026-03-02T10:00:00+00:00' });
        yak.answers[bodyOf('apireq01new')] = { ...structuredClone(yak.answers[bodyOf('apireq01r')]), id: 'apireq01new', body: '{"error":"down"}' };
    });
    await expect(page.getByTestId('api-response-status')).toContainText('503');
    await expect(page.getByTestId('api-response-body')).toContainText('down');

    const before = yak.sent.length;
    await page.getByRole('button', { name: 'Ask Yak why' }).click();
    await expect(composer(page)).toHaveValue(/GET \/v1\/orders.*503/s);
    expect(yak.sent.slice(before).filter((sent) => sent.method !== 'GET')).toEqual([]);
});

test('no answer on a GET: Send again comes first, then Ask Yak why', async ({ yak, page }) => {
    await open(yak, page, 'apireq01', () => change(yak, 'apireq01', { state: 'failed', status: null, durationMs: null, hasBody: false, bodyBytes: 0, error: 'No answer after 5 minutes.', errorKind: 'timeout', sentAt: '2026-03-02T09:50:00+00:00' }));

    await expect(page.getByText('No answer after 5 minutes.', { exact: true })).toBeVisible();
    await expect(buttonsOf(page, ['Send again', 'Ask Yak why'])).toHaveText(['Send again', 'Ask Yak why']);
    await expectEarlierResponse(page);
    await pickResponse(page, 'apireq01new');

    await page.getByRole('button', { name: 'Ask Yak why' }).click();
    await expect(composer(page)).toHaveValue(/No answer after 5 minutes/);

    yak.answer('POST', list, { status: 201, json: { ...requestOf(yak, 'apireq01').responses[0], id: 'apireq01again', state: 'sending', error: null } });
    await page.getByRole('button', { name: 'Send again' }).click();
    const sent = await yak.waitForSent('POST', list);
    expect(sent.body).toMatchObject({ requestId: 'apireq01', method: 'GET', path: '/v1/orders', keyLabel: 'Test key' });
});

test('no answer on a changing request: Ask Yak why comes first, and the app may still have done the work', async ({ yak, page }) => {
    await open(yak, page, 'apireq04', () => change(yak, 'apireq04', { state: 'failed', status: null, durationMs: null, hasBody: false, bodyBytes: 0, error: 'No answer after 5 minutes. The app may still have done the work.', errorKind: 'timeout', sentAt: '2026-03-02T09:50:00+00:00' }));

    await expect(page.getByText('No answer after 5 minutes. The app may still have done the work.', { exact: true })).toBeVisible();
    await expect(buttonsOf(page, ['Send again', 'Ask Yak why'])).toHaveText(['Ask Yak why', 'Send again']);
});

test('a 403 names the key that was used and offers no new key', async ({ yak, page }) => {
    await open(yak, page, 'apireq01', () => change(yak, 'apireq01', { status: 403, durationMs: 40, keyLabel: 'Admin key' }), undefined);
    await expect(page.getByTestId('api-response-status')).toContainText('403');
    await expect(page.getByTestId('api-key-used')).toHaveText('The API answered 403 for the key Admin key.');

    await page.getByTestId('api-tab-headers').click();
    await expect(page.getByRole('button', { name: 'Make new keys' })).toHaveCount(0);
});

test('a key that could not be made says so and offers Ask Yak to fix it', async ({ yak, page }) => {
    const sentence = 'The test key could not be made. The command exited with code 3.';
    await open(yak, page, 'apireq01', () => change(yak, 'apireq01', { state: 'failed', status: null, durationMs: null, hasBody: false, bodyBytes: 0, error: sentence, errorKind: 'key' }));

    await expect(page.getByTestId('api-response').getByText(sentence, { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Ask Yak to fix it' }).click();
    await expect(composer(page)).toHaveValue(/test key/i);
});

test('the data notice shows above the request and does not block a send', async ({ yak, page }) => {
    const notice = 'This sandbox does not have the same data as the repository. Ids may not match.';
    await open(yak, page, 'apireq01', (server) => {
        server.answers[list].dataNotice = notice;
        server.answer('POST', list, { status: 201, json: { ...requestOf(server, 'apireq01').responses[0], id: 'apireq01sent', state: 'sending', error: null } });
    });
    const text = page.getByText(notice);
    await expect(text).toBeVisible();
    const noticeBox = await text.boundingBox();
    const addressBox = await page.getByLabel('Path').boundingBox();
    expect(noticeBox!.y).toBeLessThan(addressBox!.y);

    await expect(page.getByTestId('api-send')).toBeEnabled();
    await page.getByTestId('api-send').click();
    await yak.waitForSent('POST', list);
});

test('the sandbox was removed: the sentence and Restore preview, and the responses can be read', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'destroyed', steps: [], log: [], error: null, url: null } });
    await open(yak, page, 'apireq01', undefined, inState('destroyed', true));

    await expect(page.getByText('Restoring starts with fresh data, so old ids may not work.')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Restore preview' })).toBeVisible();
    await expect(page.getByTestId('api-response-body')).toBeVisible();
});

for (const state of ['not_created', 'not_started', 'create_failed', 'waiting_for_slot']) {
    test(`no sandbox was created yet (${state}): no send, and the responses can be read`, async ({ yak, page }) => {
        yak.answer('GET', '/threads/thread01/preview/status', { json: { state, steps: [], log: [], error: null, url: null } });
        await open(yak, page, 'apireq01', undefined, (props) => {
            inState(state)(props);
            props.thread.sandboxState = 'none';
        });

        await expect(page.getByTestId('api-send')).toBeDisabled();
        await expect(page.getByTestId('api-response-body')).toBeVisible();
    });
}

test('a held thread says that its sandbox waits, not that it is being created', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'not_started', steps: [], log: [], error: null, url: null } });
    await open(yak, page, 'apireq01', undefined, inState('not_started'));

    await expect(page.getByTestId('preview-progress-current')).toHaveText('Waiting to create the sandbox');
});

test('the card of a sandbox that is being created goes away once the app is ready', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'not_created', steps: [], log: [], error: null, url: null } });
    await open(yak, page, 'apireq01', undefined, inState('not_created'));
    await expect(page.getByTestId('preview-progress-current')).toHaveText('Creating the sandbox');

    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'ready', steps: [], log: [], error: null, url: 'https://t-acmeapp01.yak.example.com/' } });
    await page.clock.fastForward(2000);

    await expect(page.getByTestId('preview-progress')).toHaveCount(0);
});

test('the app failed to start: the existing card with its actions, and the responses can be read', async ({ yak, page }) => {
    await open(yak, page, 'apireq01', undefined, (props) => {
        inState('failing')(props);
        props.thread.preview.port = 3000;
        props.thread.preview.coldStartCommand = 'npm run dev';
    });

    await expect(page.getByTestId('preview-state-failing')).toContainText('The app did not answer on port 3000');
    await expect(page.getByTestId('preview-retry')).toBeVisible();
    await expect(page.getByTestId('preview-ask-claude')).toBeVisible();
    await expect(page.getByTestId('preview-edit-manifest')).toBeVisible();
    await expect(page.getByTestId('api-response-body')).toBeVisible();
});

test('the manifest is missing: the existing card with its action, and the responses can be read', async ({ yak, page }) => {
    await open(yak, page, 'apireq01', undefined, inState('no_manifest'));

    await expect(page.getByTestId('preview-state-no-manifest')).toContainText('Tell Yak how to run this app');
    await expect(page.getByTestId('preview-ask-claude-add')).toBeVisible();
    await expect(page.getByTestId('api-response-body')).toBeVisible();
});

test('the manifest is not valid: the existing card', async ({ yak, page }) => {
    await open(yak, page, 'apireq01', undefined, inState('invalid_manifest'));

    await expect(page.getByTestId('preview-state-invalid-manifest')).toContainText('The preview file is not valid');
    await expect(page.getByTestId('api-response-body')).toBeVisible();
});

test('a waiting request follows the sandbox even when the page said it was ready', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'starting_dev_server', steps: [], log: [], error: null, url: null } });
    await open(yak, page, 'apireq01', () => change(yak, 'apireq01', { state: 'waiting', status: null, durationMs: null, hasBody: false, bodyBytes: 0, finishedAt: null, sentAt: null }));

    await expect(page.getByTestId('preview-progress-current')).toHaveText('Starting the dev server');
});

test('the thread is closed: the sentence, Start a new thread, and no send', async ({ yak, page }) => {
    await open(yak, page, 'apireq01', undefined, inState('closed'));

    await expect(page.getByText('This thread is closed. You can read the responses, but not send.')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Start a new thread' })).toHaveAttribute('href', '/threads/new');
    await expect(page.getByTestId('api-send')).toBeDisabled();
    await expect(page.getByTestId('api-response-body')).toBeVisible();
});

test('the thread runs on a person\'s computer: the existing card', async ({ yak, page }) => {
    await open(yak, page, 'apireq01', undefined, inState('local_machine'));

    await expect(page.getByTestId('preview-state-local')).toContainText('This thread runs on your computer');
    await expect(page.getByTestId('api-response-body')).toBeVisible();
});

test('a cut body says how much is shown, and a body that is not text shows type and size', async ({ yak, page }) => {
    await open(yak, page, 'apireq01', () => change(yak, 'apireq01', { bodyBytes: 6_710_886, cutBytes: 6_710_886 - 1_048_576, isBodyCut: true }));
    await expect(page.getByText('Showing the first 1 MB of 6.4 MB.')).toBeVisible();

    // The cut sentence stays next to the sentence about the code.
    yak.answers[list].threadFingerprint = 'now';
    requestOf(yak, 'apireq01').responses[0].codeFingerprint = 'before';
    yak.append('api_requests.changed', {});
    await expect(page.getByText('The code changed after this was sent. Send it again to check the current code.')).toBeVisible();
    await expect(page.getByTestId('api-response-cut')).toHaveText('Showing the first 1 MB of 6.4 MB.');

    await pickResponse(page, 'apireq01r');
    change(yak, 'apireq01', { contentType: 'image/png', bodyBytes: 2048, hasBody: false, id: 'apireq01png' });
    yak.answers[bodyOf('apireq01png')] = { id: 'apireq01png', body: null, headers: [], contentType: 'image/png', bodyBytes: 2048, cutBytes: 0, isBodyCut: false };
    yak.append('api_requests.changed', {});
    await pickResponse(page, 'apireq01png');
    await expect(page.getByTestId('api-response-not-text')).toHaveText('image/png, 2 KB. This is not text, so it is not shown.');
});

const author = { id: 1, name: 'Jane Cooper', firstName: 'Jane', initials: 'JC', avatarUrl: null, colour: 1 };
const noteOnThirdRequest = {
    id: 11, number: 1, state: 'ready', surface: 'api_response', anchor: { responseId: 'apireq03r', requestId: 'apireq03', threadId: 'thread02', requestName: 'Refuses a bad total', method: 'GET', path: '/v1/orders', status: 422 },
    body: 'Look at the second take.', isMine: true, canEdit: true, author, sendKey: null, sentAt: null, answeredAt: null, outcome: null, outcomeSummary: null, createdAt: '2026-03-02T09:30:00+00:00', attachments: [],
};

test('a request that something opens is not called deleted while the list of its thread is still loading', async ({ yak, page }) => {
    let release: () => void = () => undefined;
    const gate = new Promise<void>((resolve) => (release = resolve));
    yak.answer('GET', '/threads/thread01/notes', { json: { notes: [noteOnThirdRequest], waitingSendKeys: [] } });
    await yak.open('thread/api-requests', (props) => {
        const own = props.thread.preview.targets[0];
        props.thread.preview.targets.push({ ...structuredClone(own), threadId: 'thread02', title: 'Try a second take', kind: 'implement' });
    }, previewTab);
    for (const path of Object.keys(yak.answers).filter((key) => key.startsWith('/threads/thread01/api-'))) {
        yak.answers[path.replace('/threads/thread01/', '/threads/thread02/')] = structuredClone(yak.answers[path]);
    }
    yak.answers[list].requests = yak.answers[list].requests.filter((request: Json) => request.id !== 'apireq03');
    const second = yak.answers['/threads/thread02/api-requests'];
    yak.answer('GET', '/threads/thread02/api-requests', async () => {
        await gate;

        return { json: second };
    });
    await page.getByTestId('preview-view-requests').click();
    await expect(page.getByTestId('api-request-item-apireq01')).toBeVisible();

    await showFromList(page, 1);
    await expect(page.getByTestId('preview-target-picker')).toContainText('Try a second take');
    await expect(page.getByTestId('api-request-missing')).toHaveCount(0);
    release();
    await expect(page.getByTestId('api-request-item-apireq03')).toHaveAttribute('aria-current', 'true');
    await expect(page.getByTestId('api-request-missing')).toHaveCount(0);
});

test('a result that the refresh brought before the send resolved is still announced', async ({ yak, page }) => {
    await open(yak, page);
    const region = page.getByTestId('api-response-announce');
    let release: () => void = () => undefined;
    const gate = new Promise<void>((resolve) => (release = resolve));
    yak.answer('POST', list, async () => {
        const request = requestOf(yak, 'apireq01');
        const sent = { ...structuredClone(request.responses[0]), id: 'apireq01sent', status: 422, durationMs: 84, createdAt: '2026-03-02T10:00:00+00:00' };
        request.responses.unshift(sent);
        yak.answers[bodyOf('apireq01sent')] = { ...structuredClone(yak.answers[bodyOf('apireq01r')]), id: 'apireq01sent' };
        yak.answers[`${list}/apireq01`] = { id: 'apireq01', response: { id: 'apireq01sent', method: 'GET', path: '/v1/orders', parameters: [], headers: [], body: '', keyLabel: 'Test key' } };
        yak.append('api_requests.changed', {});
        await gate;

        return { status: 201, json: sent };
    });
    await page.getByLabel('min_total value', { exact: true }).fill('0.5');
    await page.getByTestId('api-send').click();
    await expect(region).toHaveText('');
    release();
    await expect(region).toHaveText('422, 84 milliseconds');
    await page.getByLabel('Response shown').click();
    await expect(page.getByTestId(/^api-response-option-/)).toHaveCount(2);
});

test.describe('on a phone', () => {
    test.use(phone);

    test('one request at a time behind a menu, every control reachable, targets of 44 px, no sideways scroll', async ({ yak, page }) => {
        await yak.open('thread/api-requests', undefined, previewTab);
            await page.getByTestId('preview-view-requests').click();
        await expect(page.getByTestId('api-requests-view')).toBeVisible();

        const menu = page.getByTestId('api-request-menu');
        await expect(menu).toBeVisible();
        await expect(page.getByTestId('api-request-list')).toBeHidden();
        await menu.click();
        await expect(page.getByTestId('api-request-list')).toBeVisible();
        await expectTouchTarget(page.getByTestId('api-new-request'));
        await expectTouchTarget(page.getByTestId('api-request-list').getByRole('button'));
        await page.getByTestId('api-request-item-apireq01').click();
        await expect(page.getByTestId('api-request-list')).toBeHidden();
        await expect(menu).toContainText('Lists large orders');

        const view = page.getByTestId('api-requests-view');
        await expect(page.getByTestId('api-response-status')).toBeVisible();
        await expectTouchTarget(menu);
        await expectTouchTarget(page.getByLabel('Method'));
        await expectTouchTarget(page.getByLabel('Path'));
        await expectTouchTarget(page.getByTestId('api-send'));
        await expectTouchTarget(page.getByRole('tab'));
        await expectTouchTarget(page.getByLabel('Response shown'));
        await expectTouchTarget(page.getByTestId('api-response-add-note'));
        await expectTouchTarget(page.getByTestId('api-response-menu'));
        await expectTouchTarget(page.getByTestId('api-param-row').first().getByRole('textbox'));
        await expectTouchTarget(page.getByTestId('api-param-row').first().locator('label'));
        await expectTouchTarget(page.getByRole('button', { name: /^Remove/ }).first());

        const overflow = await page.evaluate(() => ({ page: document.documentElement.scrollWidth - window.innerWidth, view: (document.querySelector('[data-testid="api-requests-view"]') as HTMLElement).scrollWidth - (document.querySelector('[data-testid="api-requests-view"]') as HTMLElement).clientWidth }));
        expect(overflow.page).toBeLessThanOrEqual(0);
        expect(overflow.view).toBeLessThanOrEqual(0);
        await expect(view).toBeVisible();
    });
});

test('switching the Preview target shows that thread\'s requests, not the last thread\'s choice', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/notes', { json: { notes: [noteOnThirdRequest], waitingSendKeys: [] } });
    await yak.open('thread/api-requests', (props) => {
        const own = props.thread.preview.targets[0];
        props.thread.preview.targets.push({ ...structuredClone(own), threadId: 'thread02', title: 'Try a second take', kind: 'implement' });
    }, previewTab);
    for (const path of Object.keys(yak.answers).filter((key) => key.startsWith('/threads/thread01/api-'))) {
        yak.answers[path.replace('/threads/thread01/', '/threads/thread02/')] = structuredClone(yak.answers[path]);
    }
    await page.getByTestId('preview-view-requests').click();
    await expect(page.getByTestId('api-request-item-apireq01')).toBeVisible();

    await showFromList(page, 1);
    await expect(page.getByTestId('preview-target-picker')).toContainText('Try a second take');
    await expect(page.getByTestId('api-request-item-apireq03')).toHaveAttribute('aria-current', 'true');

    await expect(page.getByLabel('Path', { exact: true })).toBeEnabled();
    await page.getByLabel('Path', { exact: true }).fill('/v1/typed-on-the-second-thread');
    yak.answers['/threads/thread01/api-requests'].requests = (yak.answers[list].requests as Json[]).filter((request) => request.id !== 'apireq03');
    await page.getByTestId('preview-target-picker').click();
    await page.getByRole('option', { name: /^Branch preview/ }).click();
    await expect(page.getByTestId('api-request-item-apireq03')).toHaveCount(0);
    await expect(page.getByTestId('api-request-missing')).toHaveCount(0);
    await expect(page.getByTestId('api-response')).toBeVisible();
    // The draft belongs to the other thread and is kept under its key, not written into this thread's.
    expect(await page.evaluate(() => window.sessionStorage.getItem('yak.apiDrafts.thread01') ?? '{}')).toBe('{}');
    expect(await page.evaluate(() => window.sessionStorage.getItem('yak.apiDrafts.thread02') ?? '{}')).toContain('typed-on-the-second-thread');
});

test.describe('Ask Yak on a phone', () => {
    test.use(phone);

    test('Ask Yak why moves to the chat tab with the message in the composer', async ({ yak, page }) => {
        await yak.open('thread/api-requests', undefined, previewTab);
        change(yak, 'apireq01', { state: 'failed', status: null, durationMs: null, hasBody: false, bodyBytes: 0, error: 'No answer after 5 minutes.', errorKind: 'timeout', sentAt: '2026-03-02T09:50:00+00:00' });
        await page.getByTestId('preview-view-requests').click();
        await page.getByTestId('api-request-menu').click();
        await page.getByTestId('api-request-item-apireq01').click();
        await pickResponse(page, 'apireq01new');
        await page.getByRole('button', { name: 'Ask Yak why' }).click();

        await expect(composer(page)).toBeVisible();
        await expect(composer(page)).toHaveValue(/No answer after 5 minutes/);
    });
});
