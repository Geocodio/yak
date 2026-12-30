import type { AskMessage } from '@/types/ask';
import { expect, test, type Yak } from '../support/yak.ts';

/* Files in the question box, in a question, and on their way to a thread. */

const MESSAGES = '/ask/messages';
const pixel = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');
const image = { name: 'login.png', mimeType: 'image/png', buffer: pixel };
const log = { name: 'app.log', mimeType: 'text/plain', buffer: Buffer.from('boom') };
const exportQuestion = (yak: Yak): AskMessage => yak.answers[MESSAGES].messages.find((message: AskMessage) => message.attachments.length > 0);

async function openConversation(yak: Yak) {
    await yak.open('ask/home');
    await yak.page.keyboard.press('Control+j');
    const room = yak.page.getByTestId('ask-conversation');
    await expect(room.getByTestId('ask-field')).toBeFocused();

    return { room, field: room.getByTestId('ask-field'), picker: room.getByTestId('attachment-input'), tiles: room.getByTestId('draft-attachment'), ask: room.getByRole('button', { name: 'Ask', exact: true }) };
}

test('files go with a question, a failed upload keeps them, and a second try sends them again', async ({ yak, page }) => {
    const { room, field, picker, tiles, ask } = await openConversation(yak);
    await field.fill('What is this?');
    await picker.setInputFiles([image, log]);
    await expect(tiles).toHaveCount(2);
    await expect(field).toHaveValue('What is this? [Image #1] [File #2] ');

    yak.answer('POST', MESSAGES, { status: 422, json: { errors: { 'attachments.0': ['This file could not be uploaded.'] } } });
    await ask.click();
    await expect(field).toHaveValue('');
    await expect(tiles).toHaveCount(0);
    const unsent = page.getByTestId('ask-unsent');
    await expect(unsent.getByTestId('ask-trouble')).toContainText('This file could not be uploaded.');
    await expect(unsent.getByRole('button', { name: 'View login.png' })).toBeVisible();

    yak.answer('POST', MESSAGES, () => {
        const message = { ...exportQuestion(yak), id: 90, question: 'What is this? [Image #1] [File #2]', thread: null };
        yak.answers[MESSAGES].messages.push(message);

        return { status: 201, json: { message } };
    });
    await unsent.getByTestId('ask-again').click();
    await expect(room.locator('#ask-90').getByTestId('sent-attachments')).toBeVisible();
    const [first, second] = yak.sentTo('POST', MESSAGES).map((sent) => String(sent.body));
    expect(second).toContain('filename="login.png"');
    expect(second).toContain('filename="app.log"');
    expect(second).toContain('File #2');
    const keyOf = (body: string) => /name="send_key"\s+(\S+)/.exec(body)?.[1];
    expect(keyOf(second)).toBe(keyOf(first));
});

test('files that were not sent are lost with a reload, and Yak asks for them again', async ({ yak, page }) => {
    const { field, picker, tiles, ask } = await openConversation(yak);
    await field.fill('What is this?');
    await picker.setInputFiles([image]);
    await expect(tiles).toHaveCount(1);
    yak.answer('POST', MESSAGES, { status: 422, json: { errors: { attachments: ['No.'] } } });
    await ask.click();
    await expect(page.getByTestId('ask-trouble')).toBeVisible();

    await page.reload();
    await page.getByTestId('ask-yak').click();
    await expect(page.getByTestId('ask-trouble')).toContainText('Attach them again.');
    await expect(page.getByTestId('ask-again')).toHaveCount(0);
    await page.getByTestId('ask-write-again').click();
    await expect(page.getByTestId('ask-field')).toHaveValue('What is this?');
    await expect(page.getByTestId('ask-unsent')).toHaveCount(0);
});

test('text and files stay when the conversation closes halfway, and new files are numbered after them', async ({ yak, page }) => {
    const { field, picker, tiles } = await openConversation(yak);
    await field.fill('Look');
    await picker.setInputFiles([image]);
    await expect(tiles).toHaveCount(1);
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('ask-conversation')).toHaveCount(0);

    await page.keyboard.press('Control+j');
    await expect(tiles).toHaveCount(1);
    await picker.setInputFiles([log]);
    await expect(field).toHaveValue('Look [Image #1] [File #2] ');
    await tiles.first().hover();
    await tiles.first().getByTestId('attachment-remove').click();
    await expect(field).toHaveValue('Look [File #2] ');
});

for (const how of ['paste', 'drop'] as const) {
    test(`a ${how} of a file in the palette opens the conversation with the file and the text`, async ({ yak, page }) => {
        await yak.open('ask/home');
        await page.keyboard.press('Control+k');
        await page.getByTestId('app-palette').fill('What is this?');
        await page.getByTestId('app-palette').evaluate((input, kind) => {
            const data = new DataTransfer();
            data.items.add(new File(['x'], 'image.png', { type: 'image/png' }));
            input.dispatchEvent(kind === 'paste' ? new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }) : new DragEvent('drop', { dataTransfer: data, bubbles: true, cancelable: true }));
        }, how);

        await expect(page.getByTestId('app-palette')).toHaveCount(0);
        const room = page.getByTestId('ask-conversation');
        await expect(room.getByTestId('ask-field')).toHaveValue('What is this? [Image #1] ');
        await expect(room.getByTestId('draft-attachment')).toHaveCount(1);
        await expect(room.getByTestId('ask-field')).toBeFocused();
        expect(yak.sentTo('POST', MESSAGES)).toHaveLength(0);
    });
}

test('a thread takes along the files that stay ticked, from an answer and from work', async ({ yak, page }) => {
    await yak.open('ask/home', undefined, undefined, (saved) => {
        const message = saved.answers?.[MESSAGES].messages.find((other: AskMessage) => other.attachments.length > 0);
        message.thread = null;
    });
    await page.keyboard.press('Control+j');
    const [kept, left] = exportQuestion(yak).attachments;
    yak.answer('POST', '/ask/threads', { status: 422, json: { errors: { title: ['No.'] } } });
    await page.locator('article', { hasText: 'Why is the nightly export slow?' }).getByTestId('ask-make-thread').click();
    await expect(page.getByTestId('ask-draft-title')).toHaveValue('Why is the nightly export slow? The times are in and');
    await page.getByRole('checkbox', { name: left.name }).click();
    await page.getByTestId('ask-draft-start').click();
    const { body } = await yak.waitForSent('POST', '/ask/threads');
    expect(body).toMatchObject({ files: [kept.id], file_refs: ['Image #1'] });
    expect(body.description).toContain('[Image #1]');
    expect(body.description).not.toContain('[File #2]');
    await page.getByTestId('ask-draft-close').click();

    const room = page.getByTestId('ask-conversation');
    await room.getByTestId('ask-field').fill('fix the login page as shown');
    await room.getByTestId('attachment-input').setInputFiles([image]);
    await room.getByTestId('ask-start-thread').click();
    await expect(page.getByRole('checkbox', { name: 'login.png' })).toBeChecked();
    await page.getByTestId('ask-draft-start').click();
    const sent = String((await yak.waitForSent('POST', '/ask/threads', 2)).body);
    expect(sent).toContain('filename="login.png"');
    expect(sent).toContain('fix the login page as shown [Image #1]');
});
