import { expect, test } from '../support/yak.ts';

const answers = '/threads/thread01/clarification-answers';
/** Leaves the second question of the live page alone. */
const keepWidthQuestion = (props: { question: { questions: unknown[] } | null }): void => {
    props.question!.questions = [props.question!.questions[1]];
};
const form = (page: import('playwright/test').Page) => page.getByTestId('questions-form');

test.describe("Yak's questions", () => {
    test('shows the form with its footer, answers some questions, skips one, uses Other and the note, and sends', async ({ yak, page }) => {
        await yak.open('thread/questions/clarification');
        yak.answer('POST', answers, () => {
            yak.props.question = null;
            yak.props.card = null;
        });

        await expect(form(page)).toContainText('Your answers are sent as your next message.');
        await page.getByTestId('question-scope').getByText('Small').click();
        await expect(page.getByTestId('questions-submit')).toHaveCount(0);
        await page.getByTestId('questions-next').click();
        await page.getByTestId('question-data').getByText('Other').click();
        await page.getByTestId('question-data-other').fill('Use staging');
        await page.getByTestId('questions-note').fill('Thanks');
        await page.getByTestId('questions-next').click();
        await expect(page.getByText('2 of 3 answered')).toBeVisible();
        await page.getByTestId('questions-submit').click();

        expect((await yak.waitForSent('POST', answers)).body).toEqual({
            answers: { scope: { choices: ['Small'], other: null }, data: { choices: [], other: 'Use staging' }, demo: { choices: [], other: null } },
            note: 'Thanks',
        });
        await expect(form(page)).toHaveCount(0);
    });

    test.describe('on a small phone', () => {
        test.use({ viewport: { width: 375, height: 667 }, isMobile: true, hasTouch: true });

        test('keeps the composer on screen with the form open, and its Send button once the field is tapped', async ({ yak, page }) => {
            await yak.open('thread/questions/clarification');
            await expect(form(page)).toBeVisible();

            await page.getByTestId('thread-composer-input').click();
            await expect(page.getByTestId('thread-send')).toBeVisible();
            for (const testId of ['thread-composer', 'thread-composer-input', 'thread-send']) {
                await expect(page.getByTestId(testId)).toBeInViewport({ ratio: 1 });
            }
            await expect.poll(() => page.evaluate(() => document.documentElement.scrollHeight <= window.innerHeight + 1)).toBe(true);
        });
    });
});

test.describe("Claude's live question", () => {
    test('shows a stepper through the questions, keeps earlier answers and takes the keyboard focus along', async ({ yak, page }) => {
        await yak.open('thread/questions/live');
        await expect(page.getByTestId('questions-live')).toContainText('Yak is waiting for your answer · 2 questions');
        await expect(page.getByTestId('questions-note')).toHaveCount(0);
        await expect(page.getByTestId('questions-submit')).toHaveCount(0);
        await expect(page.getByTestId('questions-stepper')).toBeVisible();
        await expect(page.getByTestId('question-q2')).toBeHidden();
        await expect(page.getByTestId('questions-back')).toHaveCount(0);

        await page.getByTestId('question-q1').getByRole('checkbox').first().click();
        await page.getByTestId('questions-next').click();
        await expect(page.getByTestId('question-q2')).toBeVisible();
        await expect(page.getByTestId('question-q1')).toBeHidden();
        await expect(page.getByTestId('questions-next')).toHaveCount(0);
        await expect(page.locator('#question-q2-label')).toBeFocused();

        await page.getByTestId('question-q2').getByRole('radio').first().click();
        await page.getByTestId('questions-back').click();
        await expect(page.locator('#question-q1-label')).toBeFocused();
        await page.getByTestId('questions-step-q1').click();
        await expect(page.getByTestId('question-q1').getByRole('checkbox').first()).toHaveAttribute('aria-checked', 'true');
        await page.getByTestId('questions-next').click();
        await page.getByTestId('questions-submit').click();

        expect((await yak.waitForSent('POST', answers)).body).toEqual({
            answers: { q1: { choices: ['Contacts'], other: null }, q2: { choices: ['Desktop'], other: null } },
            note: '',
        });
    });

    test('shows a single question without a stepper', async ({ yak, page }) => {
        await yak.open('thread/questions/live', keepWidthQuestion);

        await expect(page.getByTestId('question-q2')).toBeVisible();
        await expect(page.getByTestId('questions-stepper')).toHaveCount(0);
        await expect(page.getByTestId('questions-next')).toHaveCount(0);
    });

    test('sends an optional note with the picked answer, and the note follows a changed pick', async ({ yak, page }) => {
        await yak.open('thread/questions/live', keepWidthQuestion);
        await expect(page.getByTestId('question-q2-add-note')).toHaveCount(0);

        await page.getByTestId('question-q2').getByRole('radio').first().click();
        await page.getByTestId('question-q2-add-note').click();
        await page.getByTestId('question-q2-note').fill('But keep it narrow on phones');
        await page.getByTestId('question-q2').getByRole('radio').nth(1).click();
        await expect(page.getByTestId('question-q2-note')).toHaveValue('But keep it narrow on phones');
        await page.getByTestId('questions-submit').click();

        expect((await yak.waitForSent('POST', answers)).body.answers.q2).toEqual({ choices: ['Laptop'], other: 'But keep it narrow on phones' });
    });

    test('offers the note on every picked option and keeps it on the one it was opened on', async ({ yak, page }) => {
        await yak.open('thread/questions/live', (props: { question: { questions: unknown[] } | null }) => {
            props.question!.questions = [props.question!.questions[0]];
        });
        const question = page.getByTestId('question-q1');

        await question.getByRole('checkbox', { name: 'Contacts' }).click();
        await question.getByRole('checkbox', { name: 'Deals' }).click();
        await expect(question.getByTestId('question-q1-add-note')).toHaveCount(2);

        await question.getByTestId('question-q1-add-note').first().click();
        await expect(question.getByTestId('question-q1-add-note')).toHaveCount(0);
        await expect(question.getByRole('checkbox', { name: 'Contacts' }).locator('..').getByTestId('question-q1-note')).toBeVisible();
        await page.getByTestId('question-q1-note').fill('Only active ones');
        await page.getByTestId('questions-submit').click();

        expect((await yak.waitForSent('POST', answers)).body.answers.q1).toEqual({ choices: ['Contacts', 'Deals'], other: 'Only active ones' });
    });

    test('drops a removed note from the answer', async ({ yak, page }) => {
        await yak.open('thread/questions/live', keepWidthQuestion);

        await page.getByTestId('question-q2').getByRole('radio').first().click();
        await page.getByTestId('question-q2-add-note').click();
        await page.getByTestId('question-q2-note').fill('Never mind');
        await page.getByTestId('question-q2-remove-note').click();
        await expect(page.getByTestId('question-q2-note')).toHaveCount(0);
        await page.getByTestId('questions-submit').click();

        expect((await yak.waitForSent('POST', answers)).body.answers.q2).toEqual({ choices: ['Desktop'], other: null });
    });

    test('leads to a question that was jumped over before the answers can be sent', async ({ yak, page }) => {
        await yak.open('thread/questions/clarification');

        await page.getByTestId('questions-step-demo').click();
        await expect(page.getByTestId('questions-submit')).toHaveCount(0);
        await page.getByTestId('questions-next').click();
        await expect(page.getByTestId('question-data')).toBeVisible();
        await page.getByTestId('questions-next').click();

        await expect(page.getByTestId('question-demo')).toBeVisible();
        await expect(page.getByTestId('questions-submit')).toBeDisabled();
    });

    test('does not send on a double click on Next', async ({ yak, page }) => {
        await yak.open('thread/questions/live');
        await page.getByTestId('question-q1').getByRole('checkbox').first().click();

        // The mouse stays in place, as a person's does, so the second click lands on Send answers.
        await page.getByTestId('questions-next').scrollIntoViewIfNeeded();
        const box = (await page.getByTestId('questions-next').boundingBox())!;
        await page.mouse.dblclick(box.x + box.width - 20, box.y + box.height / 2);

        await expect(page.getByTestId('question-q2')).toBeVisible();
        await expect(page.getByTestId('questions-submit')).toBeEnabled();
        expect(yak.sent.filter((sent) => sent.path === answers)).toEqual([]);
    });

    test('cancels the questions', async ({ yak, page }) => {
        await yak.open('thread/questions/live');
        yak.answer('POST', answers, () => {
            yak.props.question = null;
        });

        await page.getByTestId('questions-cancel').click();

        expect((await yak.waitForSent('POST', answers)).body).toEqual({ cancel: true });
        await expect(form(page)).toHaveCount(0);
    });

    test('shows the cancel in the conversation, with the questions as not answered', async ({ yak, page }) => {
        await yak.open('thread/questions/cancelled');

        await expect(page.getByText("cancelled Yak's questions")).toBeVisible();
        await expect(page.getByTestId('answered-question').first()).toContainText('Not answered');
        await expect(form(page)).toHaveCount(0);
    });

    test('shows the files of an answer as a queued message when Claude cannot take them now', async ({ yak, page }) => {
        await yak.open('thread/questions/live', keepWidthQuestion);
        yak.answer('POST', '/threads/thread01/messages', () => {
            yak.props.queuedMessages = [{ id: 1, text: '[Image #1]  laptop', mode: 'queue', source: 'thread', sourceLabel: null, authorName: 'Jane Cooper', sentAt: '2026-03-02T09:30:00+00:00', canSteer: false, canSwitch: false, canRemove: true, canEditText: true, canRaise: false, attachments: [{ id: 1, name: 'shot.png', reference: 'Image #1', url: '/files/1', mimeType: 'image/png', size: 100, isImage: true, previewKind: 'image', downloadUrl: '/files/1' }], author: null, position: 1 }];

            return { json: { status: 'queued', notice: 'Your files go to Yak with the next message.' } };
        });

        await page.getByTestId('attachment-input').setInputFiles({ name: 'shot.png', mimeType: 'image/png', buffer: Buffer.from('png') });
        await expect(page.getByTestId('draft-attachment')).toHaveCount(1);
        await page.getByTestId('thread-composer-input').pressSequentially(' laptop');
        await expect(page.getByTestId('thread-composer-input')).toHaveValue('[Image #1]  laptop');
        await page.getByTestId('thread-send').click();

        await expect(page.getByText('Your files go to Yak with the next message.')).toBeVisible();
        await expect(page.getByTestId('queued-message-1')).toContainText('laptop');
        await expect(page.getByTestId('queued-message-1')).toContainText('Next');
        await expect(page.getByTestId('queued-message-1').locator('[aria-label="1 attached"]')).toBeVisible();
    });
});

test.describe('what Claude attaches to a question', () => {
    test.beforeEach(async ({ yak }) => {
        const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', 'base64').toString('latin1');
        yak.answer('GET', /\/files\/[^/]+\/raw$/, (sent) => (sent.path.endsWith('V9TH/raw') || sent.path.endsWith('1C/raw') ? { body: png, contentType: 'image/png' } : { body: '<!doctype html><p>Mockup</p>', contentType: 'text/html' }));
    });

    test('shows the context at rest and hides it on request', async ({ yak, page }) => {
        await yak.open('thread/questions/attachments');
        await expect(page.getByTestId('question-context').locator('img[alt="Flow today"]')).toBeVisible();
        await expect(page.getByText('![Flow today]')).toHaveCount(0);

        await page.getByTestId('question-context-toggle').click();

        await expect(page.getByTestId('question-context').locator('img')).toHaveCount(0);
    });

    test("shows the options with a file as cards, in Claude's order", async ({ yak, page }) => {
        await yak.open('thread/questions/attachments');

        await expect(page.getByTestId('question-option-card')).toHaveCount(2);
        await expect(page.locator('[data-testid="question-option-card"] iframe[sandbox="allow-scripts"]')).toBeVisible();
        await expect(page.locator('[data-testid="question-option-card"] img[alt="Charlie chart"]')).toBeVisible();
        const labels = await page.getByTestId('question-q1').getByRole('radio').evaluateAll((rows) => rows.map((row) => (row as HTMLElement).innerText.trim().split('\n')[0]));
        expect(labels).toEqual(['Alpha', 'Bravo', 'Charlie', 'Other']);
    });
});
