import type { Page } from 'playwright/test';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';
import { previewTab } from './helpers.ts';

/* A note on an API response. The server is the saved page `thread/api-requests`. */
const list = '/threads/thread01/api-requests';
const notesPath = '/threads/thread01/notes';
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Json = any;

const author = { id: 1, name: 'Jane Cooper', firstName: 'Jane', initials: 'JC', avatarUrl: null, colour: 1 };

/** A stored note on a response, as the notes route lists it. */
const noteOn = (number: number, requestId: string, responseId: string, body: string, state = 'ready', threadId = 'thread01'): Json => ({
    id: number + 10, number, state, surface: 'api_response',
    anchor: { responseId, requestId, threadId, requestName: 'Refuses a bad total', method: 'GET', path: '/v1/orders', status: 200 },
    body, isMine: true, canEdit: true, author, sendKey: null, sentAt: null, answeredAt: null, outcome: null, outcomeSummary: null, createdAt: '2026-03-02T09:30:00+00:00',
});

/** The notes route: lists what is stored and stores what is posted. */
function answerNotes(yak: Yak, stored: Json[] = []): Json[] {
    yak.answer('GET', notesPath, () => ({ json: { notes: stored, waitingSendKeys: [] } }));
    yak.answer('POST', notesPath, ({ body }) => {
        const note = { ...noteOn(stored.length + 1, 'apireq01', body.anchor.responseId, body.body), anchor: { ...noteOn(1, 'apireq01', body.anchor.responseId, '').anchor, requestName: 'Lists large orders' } };
        stored.push(note);

        return { status: 201, json: { note } };
    });

    return stored;
}

async function openRequests(yak: Yak, page: Page, change?: (props: Json) => void): Promise<void> {
    await yak.open('thread/api-requests', change, previewTab);
    await page.getByTestId('preview-view-requests').click();
    await expect(page.getByTestId('api-requests-view')).toBeVisible();
}

const item = (page: Page, id: string) => page.getByTestId(`api-request-item-${id}`);
const value = (page: Page, name: string) => page.getByLabel(`${name} value`, { exact: true });

test('Add note opens the editor for the shown response, and Add to list puts it in the tray', async ({ yak, page }) => {
    answerNotes(yak);
    await openRequests(yak, page);
    await item(page, 'apireq01').click();
    await expect(page.getByTestId('api-response-status')).toBeVisible();

    await page.getByTestId('api-response-add-note').click();
    await expect(page.getByTestId('note-editor')).toContainText('New note · GET /v1/orders, 200 OK');
    await expect(page.getByTestId('api-response-note')).toContainText('Yak gets the request and this response with your note.');
    await page.getByTestId('note-editor-body').fill('Why is the total this low?');
    await page.getByTestId('note-editor-save').click();

    const sent = await yak.waitForSent('POST', notesPath);
    expect(sent.body).toEqual({ surface: 'api_response', body: 'Why is the total this low?', anchor: { responseId: 'apireq01r' } });
    await expect(page.getByTestId('note-editor')).toHaveCount(0);
    await expect(page.getByTestId('notes-tray')).toContainText('1 note for Yak');
});

test('N opens Add note, and N while typing in a field, the editor or the response writes an n', async ({ yak, page }) => {
    answerNotes(yak);
    await openRequests(yak, page);
    await item(page, 'apireq01').click();
    await expect(page.getByTestId('api-response-status')).toBeVisible();

    const path = page.getByLabel('Path');
    await path.click();
    await page.keyboard.press('n');
    await expect(path).toHaveValue(/n$/);
    await expect(page.getByTestId('note-editor')).toHaveCount(0);

    await page.locator('[data-testid="api-response-body"] .cm-content').click();
    await page.keyboard.press('n');
    await expect(page.getByTestId('note-editor')).toHaveCount(0);

    await page.getByTestId('api-response').click({ position: { x: 2, y: 2 } });
    await page.keyboard.press('n');
    await expect(page.getByTestId('note-editor')).toBeVisible();

    await page.getByTestId('note-editor-body').press('n');
    await expect(page.getByTestId('note-editor-body')).toHaveValue('n');
});

test('a note that opens its response while Requests is shown selects it', async ({ yak, page }) => {
    answerNotes(yak, [noteOn(1, 'apireq03', 'apireq03r', 'Check the limit.'), noteOn(2, 'apireq01', 'apireq01old', 'The older answer.')]);
    await yak.open('thread/api-requests', undefined, previewTab);
    const request = yak.answers[list].requests.find((candidate: Json) => candidate.id === 'apireq01');
    request.responses.push({ ...structuredClone(request.responses[0]), id: 'apireq01old', createdAt: '2026-03-01T09:00:00+00:00' });
    yak.answers['/threads/thread01/api-responses/apireq01old'] = { id: 'apireq01old', body: '{"older":true}', headers: [], contentType: 'application/json', bodyBytes: 14, cutBytes: 0, isBodyCut: false };
    await page.getByTestId('preview-view-requests').click();
    await expect(page.getByTestId('api-requests-view')).toBeVisible();
    await item(page, 'apireq01').click();
    await expect(item(page, 'apireq01')).toHaveAttribute('aria-current', 'true');

    await page.getByRole('button', { name: 'Open the response of note 1' }).click();
    await expect(item(page, 'apireq03')).toHaveAttribute('aria-current', 'true');
    await expect(value(page, 'min_total')).toHaveValue('1.5');

    await page.getByRole('button', { name: 'Open the response of note 2' }).click();
    await expect(item(page, 'apireq01')).toHaveAttribute('aria-current', 'true');
    await expect(page.getByLabel('Response shown')).toHaveValue('apireq01old');
});

test('a note in the conversation opens its response in Requests', async ({ yak, page }) => {
    answerNotes(yak, [noteOn(1, 'apireq03', 'apireq03r', 'Check the limit.')]);
    const message = structuredClone(savedPage('thread/files/note-set').props.messages.find((candidate: Json) => candidate.noteSet));
    message.noteSet = { notes: [{ id: 11, number: 1, surface: 'api_response', path: '/v1/orders', side: 'file', startLine: 0, endLine: 0, where: 'GET /v1/orders, 200', quote: '', body: 'Check the limit.', author }] };
    await yak.open('thread/api-requests', (props) => void props.messages.push(message), previewTab);
    await expect(page.getByTestId('note-set-card')).toContainText('GET /v1/orders, 200');

    await page.getByTestId('note-set-card').hover();
    await page.getByTestId('note-set-show-pin').click();

    await expect(page.getByTestId('api-requests-view')).toBeVisible();
    await expect(item(page, 'apireq03')).toHaveAttribute('aria-current', 'true');
});

test('a note on the response of a sub-thread is added from the parent page', async ({ yak, page }) => {
    answerNotes(yak);
    await yak.open('thread/api-requests', (props) => {
        const own = props.thread.preview.targets[0];
        props.thread.preview.targets.push({ ...structuredClone(own), threadId: 'thread02', title: 'Try a second take', kind: 'implement' });
    }, previewTab);
    for (const path of Object.keys(yak.answers).filter((key) => key.startsWith('/threads/thread01/api-'))) {
        yak.answers[path.replace('/threads/thread01/', '/threads/thread02/')] = structuredClone(yak.answers[path]);
    }
    await page.getByTestId('preview-target-picker').click();
    await page.getByTestId('preview-target-menu').getByText('Try a second take').click();
    await page.getByTestId('preview-view-requests').click();
    await item(page, 'apireq01').click();
    await expect(page.getByTestId('api-response-status')).toBeVisible();

    await page.getByTestId('api-response-add-note').click();
    await page.getByTestId('note-editor-body').fill('Same question on the second take.');
    await page.getByTestId('note-editor-save').click();

    const sent = await yak.waitForSent('POST', notesPath);
    expect(sent.body).toEqual({ surface: 'api_response', body: 'Same question on the second take.', anchor: { responseId: 'apireq01r' } });
    await expect(page.getByTestId('notes-tray')).toContainText('1 note for Yak');
});

test('a note on a sub-thread response opens that sub-thread, and a deleted request is said to be deleted', async ({ yak, page }) => {
    answerNotes(yak, [noteOn(1, 'apireq03', 'apireq03r', 'Look at the second take.', 'ready', 'thread02'), noteOn(2, 'gone0000', 'gone0000r', 'Deleted since.', 'ready', 'thread02')]);
    await yak.open('thread/api-requests', (props) => {
        const own = props.thread.preview.targets[0];
        props.thread.preview.targets.push({ ...structuredClone(own), threadId: 'thread02', title: 'Try a second take', kind: 'implement' });
    }, previewTab);
    for (const path of Object.keys(yak.answers).filter((key) => key.startsWith('/threads/thread01/api-'))) {
        yak.answers[path.replace('/threads/thread01/', '/threads/thread02/')] = structuredClone(yak.answers[path]);
    }
    // The page's own requests have no apireq03 of the sub-thread's: only thread02 lists it.
    yak.answers[list].requests = yak.answers[list].requests.filter((request: Json) => request.id !== 'apireq03');
    await expect(page.getByTestId('notes-tray')).toBeVisible();

    await page.getByRole('button', { name: 'Open the response of note 1' }).click();
    await expect(page.getByTestId('preview-target-picker')).toContainText('Try a second take');
    await expect(item(page, 'apireq03')).toHaveAttribute('aria-current', 'true');
    await expect(value(page, 'min_total')).toHaveValue('1.5');

    await page.getByRole('button', { name: 'Open the response of note 2' }).click();
    await expect(page.getByTestId('api-request-missing')).toHaveText('This request was deleted.');
});

test('a note on the response of another app opens that app\'s Requests', async ({ yak, page }) => {
    const note = noteOn(1, 'store001', 'store001r', 'Check the storefront total.');
    note.anchor.app = 'storefront';
    answerNotes(yak, [note]);
    await yak.open('thread/api-requests', (props) => {
        const second = { name: 'storefront', url: 'https://t-acmeapp01.yak.example.com/', path: '/', isDefault: false };
        props.thread.preview.apps.push(second);
        props.thread.preview.targets[0].apps.push(second);
    }, previewTab);
    const storefront = { ...structuredClone(yak.answers[list].requests[0]), id: 'store001', app: 'storefront', name: 'Lists storefront orders' };
    storefront.responses = storefront.responses.map((response: Json) => ({ ...response, id: 'store001r', requestId: 'store001' }));
    yak.answers['/threads/thread01/api-requests/store001'] = { ...structuredClone(yak.answers['/threads/thread01/api-requests/apireq01']), id: 'store001' };
    yak.answers['/threads/thread01/api-responses/store001r'] = structuredClone(yak.answers['/threads/thread01/api-responses/apireq01r']);
    yak.answer('GET', list, ({ query }) => ({ json: query.app === 'storefront' ? { ...yak.answers[list], requests: [storefront] } : yak.answers[list] }));
    await expect(page.getByTestId('notes-tray')).toBeVisible();

    await page.getByRole('button', { name: 'Open the response of note 1' }).click();
    await expect(page.getByTestId('api-requests-view')).toBeVisible();
    await expect(item(page, 'store001')).toHaveAttribute('aria-current', 'true');
    await expect(page.getByTestId('api-request-missing')).toHaveCount(0);
});
