import { expect, test } from '../support/yak.ts';

const card = (page: import('playwright/test').Page) => page.getByTestId('open-question');
const option = (page: import('playwright/test').Page, index: number) => page.getByTestId('open-question-option').nth(index);

test('answers the question of a reply with one click', async ({ yak, page }) => {
    await yak.open('thread/conversation/question', (props) => {
        props.openQuestions[0].questions.length = 1;
    });
    yak.answer('POST', '/threads/thread01/open-questions', () => {
        yak.props.openQuestions = [];
    });

    await expect(card(page)).toContainText('Yak asks');
    await expect(card(page)).not.toContainText('Anyone here can answer');
    await expect(card(page)).toContainText('Should I also change the export?');
    await option(page, 0).click();

    const sent = await yak.waitForSent('POST', '/threads/thread01/open-questions');
    expect(sent.body).toMatchObject({ answers: ['Yes, change it'], id: '01JX0000000000000000000001' });
    await expect(card(page)).toHaveCount(0);
});

test('asks several questions one at a time and takes own words', async ({ yak, page }) => {
    await yak.open('thread/conversation/question');
    yak.answer('POST', '/threads/thread01/open-questions', () => {
        yak.props.openQuestions = [];
    });

    await expect(page.getByTestId('open-question-position')).toContainText('1 of 2');
    await option(page, 0).click();
    await expect(card(page)).toContainText('Which size should the test use?');
    await page.getByTestId('open-question-back').click();
    await expect(card(page)).toContainText('Should I also change the export?');
    await option(page, 1).click();
    await page.getByTestId('open-question-write').click();
    await expect(page.getByTestId('open-question-send')).toBeDisabled();
    await page.getByTestId('open-question-words').fill('500 MB is enough');
    await page.getByTestId('open-question-send').click();

    const sent = await yak.waitForSent('POST', '/threads/thread01/open-questions');
    expect(sent.body.answers).toEqual(['No', '500 MB is enough']);
    await expect(card(page)).toHaveCount(0);
});

test('puts a question away with Not now', async ({ yak, page }) => {
    await yak.open('thread/conversation/question');
    yak.answer('DELETE', '/threads/thread01/open-questions', () => {
        yak.props.openQuestions = [];
    });

    await page.getByTestId('open-question-dismiss').click();

    await yak.waitForSent('DELETE', '/threads/thread01/open-questions');
    await expect(card(page)).toHaveCount(0);
});

test('keeps the question and says why when the answer is refused', async ({ yak, page }) => {
    await yak.open('thread/conversation/question', (props) => {
        props.openQuestions[0].questions.length = 1;
    });
    yak.answer('POST', '/threads/thread01/open-questions', () => {
        yak.props.flash.error = 'This thread is closed.';
    });

    await option(page, 0).click();

    await expect(page.getByTestId('open-question-error')).toContainText('This thread is closed.');
    await expect(card(page)).toContainText('Should I also change the export?');
    await expect(option(page, 0)).toBeEnabled();
});

test('shows the question of a sub-thread on the main thread and answers it there', async ({ yak, page }) => {
    await yak.open('thread/conversation/question-from-sub-thread');
    const subThread = yak.props.openQuestions[1].threadId as string;
    yak.answer('POST', `/threads/${subThread}/open-questions`, () => {
        yak.props.openQuestions.splice(1, 1);
    });

    await expect(page.getByTestId('open-question-position')).toContainText('1 of 2');
    await page.getByTestId('open-question-next').click();
    await expect(page.getByTestId('open-question-from')).toContainText('Website asks. Anyone here can answer.');
    await expect(card(page)).toContainText('Which page replaces it?');
    await option(page, 1).click();

    const sent = await yak.waitForSent('POST', `/threads/${subThread}/open-questions`);
    expect(sent.body.answers).toEqual(['The start page']);
    await expect(page.getByTestId('open-question-position')).toHaveCount(0);
    await expect(card(page)).toContainText('Should I also change the export?');
});

test('shows answers as a card with the questions, not as a message', async ({ yak, page }) => {
    const option = (label: string, chosen = false) => ({ label, description: null, chosen });
    await yak.open('thread/conversation/question', (props) => {
        props.openQuestions = [];
        props.messages[0].answeredQuestions = {
            questions: [
                { header: '', question: 'Should I also change the export?', options: [option('Yes, change it', true), option('No')], other: null, skipped: false },
                { header: '', question: 'Which size should the test use?', options: [option('310 MB'), option('1 GB')], other: 'What is the limit today?', skipped: false },
            ],
            note: null,
            leftToClaude: false,
            cancelled: false,
        };
    });

    const questions = page.getByTestId('answered-question');
    await expect(page.getByTestId('thread-message').first()).toContainText("answered Yak's questions");
    await expect(questions).toHaveCount(2);
    await expect(questions.nth(0).getByTestId('answered-option-chosen')).toContainText('Yes, change it');
    await expect(questions.nth(1)).toContainText('Which size should the test use?');
    await expect(questions.nth(1).getByTestId('answered-option-other')).toContainText('What is the limit today?');
});
