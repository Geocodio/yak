import type { Page } from 'playwright/test';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';

type Props = Record<string, any>;

const address = '/reviews/acme/plants-web/41';
const middle = 'b2e0a1b2c3d4e5f60718293a4b5c6d7e8f901234';
const service = 'app/Services/WateringSchedule.php';
const file = (page: Page, path: string) => page.locator(`[data-review-file="${path}"]`);
const line = (page: Page, path: string, number: number) => file(page, path).getByTestId(`diff-line-new-${number}`);

const question = (id: number, place: string, fields: Props = {}): Props => ({
    id,
    place,
    quote: null,
    question: 'Why is this needed?',
    state: 'answered',
    activity: null,
    failure: null,
    isAccountProblem: false,
    retryAt: null,
    answer: 'So the day is the day of the owner.',
    answerHtml: '<p>So the day is the day of the owner.</p>',
    askedAt: '2026-03-02T09:00:00Z',
    ...fields,
});

/** The questions of the signed-in person, kept as the server keeps them. */
function keepQuestions(yak: Yak, asked: Props[] = [], next: Props = {}): void {
    yak.answer('GET', `${address}/questions`, () => ({ json: { questions: asked } }));
    yak.answer('POST', `${address}/questions`, ({ body }) => {
        const answered = question(100 + asked.length, body.place, { quote: body.quote, question: body.question, ...next });
        asked.push(answered);

        return { status: 201, json: { question: answered } };
    });
    yak.answer('PUT', new RegExp(`^${address}/comments/[^/]+$`), ({ path, body }) => {
        const id = path.split('/').at(-1);
        yak.props.draft.comments = [{ id, place: body.place, startLine: body.start_line, body: body.body, quote: body.quote, state: body.is_kept ? 'kept' : 'saved', error: null }];

        return { json: yak.props.draft };
    });
}

const posted = (yak: Yak, count = 1) => yak.waitForSent('POST', `${address}/questions`, count);

test('a line of the code, the description and the issue each take a question, answered at that place', async ({ yak, page }) => {
    keepQuestions(yak);
    await yak.open('review-page/change');

    await line(page, service, 17).click();
    await expect(page.getByTestId('review-spot')).toHaveCount(1);
    await page.getByTestId('review-spot').getByRole('button', { name: 'Why is this needed?' }).click();
    expect((await posted(yak)).body).toMatchObject({ place: `code:${service}:RIGHT:17`, question: 'Why is this needed?' });
    await expect(file(page, service).getByTestId('review-question')).toContainText('the day of the owner');
    await expect(page.getByTestId('review-spot')).toHaveCount(0);

    await page.getByTestId('review-about-tab-pr').click();
    await page.getByTestId('annotated-text').getByText('Text messages.').click();
    await page.getByLabel('Comment', { exact: true }).fill('When do they come?');
    await page.getByTestId('review-comment-editor').getByRole('button', { name: 'Ask Yak', exact: true }).click();
    expect((await posted(yak, 2)).body).toMatchObject({ place: 'pr:8', quote: 'Text messages.', question: 'When do they come?' });
    await expect(page.getByTestId('annotated-text').getByTestId('review-question')).toContainText('the day of the owner');

    await page.getByTestId('review-about-tab-PLANT-12').click();
    await page.getByTestId('annotated-text').getByText('A reminder the evening before').click();
    await page.getByRole('button', { name: 'Is this done?' }).click();
    expect((await posted(yak, 3)).body.place).toBe('issue:PLANT-12:5');

    await expect(page.getByTestId('review-about-tab-questions')).toContainText('3');
});

test('the ready questions of a line at the bottom of the screen come into view', async ({ yak, page }) => {
    keepQuestions(yak);
    await yak.open('review-page/change');
    await line(page, service, 17).evaluate((row) => row.scrollIntoView({ block: 'end' }));

    await line(page, service, 17).click();

    await expect(page.getByTestId('review-spot').getByRole('button', { name: 'Why is this needed?' })).toBeInViewport({ ratio: 1 });
    await expect(page.getByTestId('review-spot').getByRole('button', { name: 'Cancel' })).toBeInViewport({ ratio: 1 });
});

test('the editor stays in view when a Shift-click moves it to a lower line', async ({ yak, page }) => {
    keepQuestions(yak);
    await yak.open('review-page/change');
    await line(page, service, 10).click();
    await line(page, service, 17).evaluate((row) => row.scrollIntoView({ block: 'end' }));

    await line(page, service, 17).click({ modifiers: ['Shift'] });

    await expect(page.getByTestId('review-spot')).toContainText('Lines 10 to 17');
    await expect(page.getByTestId('review-spot').getByRole('button', { name: 'Cancel' })).toBeInViewport({ ratio: 1 });
});

test('the whole pull request and a failing check are asked from their own button, and answered under Questions', async ({ yak, page }) => {
    keepQuestions(yak);
    await yak.open('review-page/change', (props: Props) => {
        props.pull.data.pull.checks = [{ name: 'tests', state: 'failing', url: null }];
    });

    await page.getByTestId('review-about-tab-questions').click();
    await expect(page.getByTestId('review-questions-empty')).toContainText('No questions yet');
    await expect(page.getByTestId('review-questions-empty').getByRole('button')).toHaveCount(3);

    await page.getByRole('button', { name: 'Ask about this pull request' }).click();
    await page.getByTestId('review-spot').getByRole('button', { name: 'What does this change do?' }).click();
    expect((await posted(yak)).body).toMatchObject({ place: 'all', quote: null });
    await expect(page.getByTestId('review-questions').getByTestId('review-question')).toHaveCount(1);

    await page.getByTestId('review-about-tab-pr').click();
    await page.getByTestId('review-checks').click();
    await page.getByRole('button', { name: 'Ask Yak why' }).click();
    expect((await posted(yak, 2)).body).toMatchObject({ place: 'all', quote: 'Check: tests', question: 'Why does this check fail?' });
    await expect(page.getByTestId('review-about-tab-questions')).toHaveAttribute('aria-selected', 'true');
});

test('an answer becomes a comment of the pending review, which the person changes first', async ({ yak, page }) => {
    keepQuestions(yak, [], { answer: 'Use the zone of the owner.\n\n[line 17](#code:app/Services/WateringSchedule.php:RIGHT:17)', answerHtml: '<p>Use the zone of the owner.</p>' });
    await yak.open('review-page/change');

    await line(page, service, 17).click();
    await page.getByRole('button', { name: 'What breaks if this is wrong?' }).click();
    const card = file(page, service).getByTestId('review-question');
    await card.getByRole('button', { name: 'Add to review' }).click();
    await expect(card.getByLabel('Comment', { exact: true })).toHaveValue('Use the zone of the owner.');
    await card.getByLabel('Comment', { exact: true }).fill('Please use the zone of the owner.');
    await card.getByRole('button', { name: 'Add to review' }).click();

    const saved = await yak.waitForSent('PUT', new RegExp('/comments/'));
    expect(saved.body).toMatchObject({ place: `code:${service}:RIGHT:17`, body: 'Please use the zone of the owner.', is_kept: false });
    await expect(file(page, service).getByTestId('review-draft-comment')).toContainText('Please use the zone of the owner.');
});

test('a list entry and a source link open their place, and a line that is gone says so', async ({ yak, page }) => {
    keepQuestions(yak, [
        question(1, 'pr:8', { quote: 'Text messages.', answerHtml: `<p><a href="#code:${service}:RIGHT:17">line 17</a></p>` }),
        question(2, `code:${service}:RIGHT:17`, { quote: 'a line that nobody wrote', question: 'What was this?' }),
    ]);
    await yak.open('review-page/change');
    await page.getByTestId('review-about-tab-questions').click();

    const list = page.getByTestId('review-questions');
    await expect(list.getByTestId('review-question').filter({ hasText: 'What was this?' })).toContainText('This line is gone');
    await expect(file(page, service).getByTestId('review-question')).toHaveCount(0);

    await list.getByRole('link', { name: 'line 17' }).click();
    await expect(line(page, service, 17)).toBeInViewport();

    await list.getByRole('button', { name: 'PR description' }).click();
    await expect(page.getByTestId('review-about-tab-pr')).toHaveAttribute('aria-selected', 'true');
    await expect(page.locator('[data-line="8"][data-picked]')).toBeVisible();
    await expect(page.getByTestId('annotated-text').getByTestId('review-question')).toBeVisible();
});

test('a source outside of the change opens beside the chosen commits, and a question there stays at its line', async ({ yak, page }) => {
    keepQuestions(yak, [question(1, 'pr:8', { quote: 'Text messages.', answerHtml: '<p><a href="#code:app/Models/Owner.php:RIGHT:50">line 50</a></p>' })]);
    yak.answer('GET', `${address}/files`, ({ query }) => ({ json: yak.answers[query.from === undefined ? `${address}/files` : `${address}/range`] }));
    await yak.open('review-page/change', (props: Props) => {
        props.pull.data.pull.lastReview = { sha: middle, state: 'changes_requested', at: '2026-02-27T09:30:00Z', url: 'https://github.com/acme/plants-web/pull/41#pullrequestreview-1' };
    });
    await expect(page.getByTestId('review-file')).toHaveCount(1);
    await page.getByTestId('review-about-tab-questions').click();
    const source = page.getByTestId('review-questions').getByRole('link', { name: 'line 50' });

    await source.click();
    await expect(line(page, 'app/Models/Owner.php', 50)).toBeInViewport();
    await expect(page.getByTestId('review-commits')).toContainText('Since your review');

    // With every change on screen the page knows that the file is outside of them.
    await page.getByRole('button', { name: 'Show everything' }).click();
    await expect(page.getByTestId('review-file')).toHaveCount(8);
    await source.click();
    await line(page, 'app/Models/Owner.php', 50).click();
    await page.getByTestId('review-spot').getByRole('button', { name: 'Why is this needed?' }).click();
    expect((await posted(yak)).body.place).toBe('code:app/Models/Owner.php:RIGHT:50');
    await expect(file(page, 'app/Models/Owner.php').getByTestId('review-question')).toContainText('the day of the owner');
});

test('an answer read at one commit becomes a comment on that commit', async ({ yak, page }) => {
    const [range] = savedPage('review-page/change').answers![`${address}/range`].data.files;
    keepQuestions(yak, [question(1, `code:${range.path}:RIGHT:17`, { quote: "        return $this->nextWatering($plant)->isSameDay(now()->addDay());" })]);
    yak.answer('GET', `${address}/files`, ({ query }) => ({ json: yak.answers[query.from === undefined ? `${address}/files` : `${address}/range`] }));
    await yak.open('review-page/change');
    await page.getByTestId('review-commits').click();
    await page.getByRole('menuitemcheckbox').nth(2).click();
    await expect(page.getByTestId('review-file')).toHaveCount(1);
    await page.getByTestId('review-about-tab-questions').click();

    const card = page.getByTestId('review-questions').getByTestId('review-question');
    await card.getByRole('button', { name: 'Add to review' }).click();
    await card.getByRole('button', { name: 'Add to review' }).click();
    expect((await yak.waitForSent('PUT', new RegExp('/comments/'))).body).toMatchObject({ head_sha: middle, is_kept: false });
});

test('an answer about a line that is gone, or that only part of the change counts, becomes a kept comment', async ({ yak, page }) => {
    keepQuestions(yak, [
        question(1, `code:${service}:RIGHT:17`, { quote: 'a line that nobody wrote', question: 'Is it gone?' }),
        question(2, `code:${service}:LEFT:17`, { quote: '        return $this->nextWatering($plant)->isTomorrow();', question: 'And the old one?' }),
    ]);
    yak.answer('GET', `${address}/files`, ({ query }) => ({ json: yak.answers[query.from === undefined ? `${address}/files` : `${address}/range`] }));
    await yak.open('review-page/change');
    await page.getByTestId('review-about-tab-questions').click();
    const add = async (asked: string, count: number) => {
        const card = page.getByTestId('review-question').filter({ hasText: asked });
        await card.getByRole('button', { name: 'Add to review' }).last().click();
        await card.getByRole('button', { name: 'Add to review' }).last().click();

        return (await yak.waitForSent('PUT', new RegExp('/comments/'), count)).body;
    };

    expect(await add('Is it gone?', 1)).toMatchObject({ place: `code:${service}:RIGHT:17`, is_kept: true });

    await yak.open('review-page/change', (props: Props) => {
        props.pull.data.pull.lastReview = { sha: props.pull.data.pull.commits[props.pull.data.pull.commits.length - 2].sha, state: 'changes_requested', at: '2026-02-27T09:30:00Z', url: 'https://github.com/acme/plants-web/pull/41#pullrequestreview-1' };
    });
    await expect(page.getByTestId('review-file')).toHaveCount(1);
    await page.getByTestId('review-about-tab-questions').click();
    expect(await add('And the old one?', 2)).toMatchObject({ place: `code:${service}:LEFT:17`, is_kept: true });
});

test('a source link to a file outside the changes opens it, with its question under the line', async ({ yak, page }) => {
    const other = 'app/Models/Owner.php';
    keepQuestions(yak, [
        question(1, 'all', { question: 'Who owns it?', answerHtml: `<p><a href="#code:${other}:RIGHT:3">Owner line 3</a></p>` }),
        question(2, `code:${other}:RIGHT:3`, { question: 'What is this line?' }),
    ]);
    await yak.open('review-page/change');
    await page.getByTestId('review-about-tab-questions').click();
    await expect(page.getByTestId('review-question').filter({ hasText: 'What is this line?' })).toContainText('Not in the changes');

    await page.getByRole('link', { name: 'Owner line 3' }).click();

    await expect(page.getByText('This pull request does not change this file.')).toBeVisible();
    await expect(line(page, other, 3)).toBeInViewport();
    await expect(file(page, other).getByTestId('review-question')).toContainText('What is this line?');
});

test('picking a commit closes a file from outside the changes', async ({ yak, page }) => {
    const other = 'app/Models/Owner.php';
    keepQuestions(yak, [question(1, 'all', { answerHtml: `<p><a href="#code:${other}:RIGHT:3">Owner line 3</a></p>` })]);
    yak.answer('GET', `${address}/files`, ({ query }) => ({ json: yak.answers[query.from === undefined ? `${address}/files` : `${address}/range`] }));
    await yak.open('review-page/change');
    await page.getByTestId('review-about-tab-questions').click();
    await page.getByRole('link', { name: 'Owner line 3' }).click();
    await expect(file(page, other)).toBeVisible();

    await page.keyboard.press('c');
    await page.getByRole('menuitemcheckbox', { name: /Show the next watering/ }).or(page.getByRole('menuitem', { name: /Show the next watering/ })).click();

    await expect(file(page, service)).toBeVisible();
    await expect(file(page, other)).toHaveCount(0);
});

test('the buttons of the banner close a file from outside the changes, also after new commits', async ({ yak, page }) => {
    const other = 'app/Models/Owner.php';
    keepQuestions(yak, [question(1, 'all', { answerHtml: `<p><a href="#code:${other}:RIGHT:3">Owner line 3</a></p>` })]);
    yak.answer('GET', `${address}/files`, ({ query }) => ({ json: yak.answers[query.from === undefined ? `${address}/files` : `${address}/range`] }));
    await yak.open('review-page/change', (props: Props) => {
        props.pull.data.pull.lastReview = { sha: props.pull.data.pull.commits[props.pull.data.pull.commits.length - 2].sha, state: 'changes_requested', at: '2026-02-27T09:30:00Z', url: 'https://github.com/acme/plants-web/pull/41#pullrequestreview-1' };
    });
    await page.getByTestId('review-about-tab-questions').click();

    for (const name of ['Show everything', 'Show what changed']) {
        await page.getByRole('link', { name: 'Owner line 3' }).click();
        await expect(file(page, other)).toBeVisible();
        await page.getByTestId('review-before').getByRole('button', { name }).click();
        await expect(file(page, other)).toHaveCount(0);
        await expect(file(page, service)).toBeVisible();
    }
});

test('another commit after a jump shows its own files', async ({ yak, page }) => {
    keepQuestions(yak, [question(1, 'code:app/Models/Plant.php:RIGHT:24')]);
    yak.answer('GET', `${address}/files`, ({ query }) => ({ json: yak.answers[query.from === undefined ? `${address}/files` : `${address}/range`] }));
    await yak.open('review-page/change');
    await page.getByTestId('review-about-tab-questions').click();
    await page.getByTestId('review-questions').getByRole('button', { name: /Plant\.php/ }).click();
    await expect(line(page, 'app/Models/Plant.php', 24)).toBeInViewport();

    await page.keyboard.press('c');
    await page.getByRole('menuitemcheckbox', { name: /Show the next watering/ }).or(page.getByRole('menuitem', { name: /Show the next watering/ })).click();

    await expect(page.getByTestId('review-commits')).toContainText('Show the next watering');
    await expect(file(page, service)).toBeVisible();
    await expect(page.getByText('This pull request does not change this file.')).toHaveCount(0);
});

test('a question that Yak looks into says so, and one that failed stays with its reason and asks again', async ({ yak, page }) => {
    keepQuestions(yak, [
        question(1, 'all', { state: 'running', activity: null, answer: null, answerHtml: null, question: 'Still open?' }),
        question(2, 'all', { state: 'failed', answer: null, answerHtml: null, failure: 'Your Claude account is at its limit.', isAccountProblem: true, question: 'At the limit?' }),
    ]);
    await yak.open('review-page/change');
    await page.getByTestId('review-about-tab-questions').click();

    await expect(page.getByTestId('review-question').filter({ hasText: 'Still open?' })).toContainText('Yak is looking');
    const failed = page.getByTestId('review-question-failed');
    await expect(failed).toContainText('at its limit');
    await expect(failed).toContainText('Your question is still here.');
    await expect(failed.getByRole('link', { name: 'Pick another account' })).toBeVisible();
    await failed.getByRole('button', { name: 'Ask again' }).click();
    expect((await posted(yak)).body).toMatchObject({ question: 'At the limit?', instead_of: 2 });
});

test('the page asks as this person only, and shows none of the questions that the server does not give them', async ({ yak, page }) => {
    let person: string | undefined;
    yak.answer('GET', `${address}/questions`, (_sent, headers) => {
        person = headers['x-ask-person'];

        return { json: { questions: [] } };
    });
    await yak.open('review-page/change');

    await page.getByTestId('review-about-tab-questions').click();
    await expect(page.getByTestId('review-questions-empty')).toBeVisible();
    await expect(page.getByTestId('review-question')).toHaveCount(0);
    expect(person).toBe(String(yak.props.auth.user.id));
});

test('a change of the review goes out in the name of the person whose page it is', async ({ yak, page }) => {
    let person: string | undefined;
    keepQuestions(yak);
    yak.answer('PUT', new RegExp(`^${address}/viewed$`), (_sent, headers) => {
        person = headers['x-ask-person'];

        return { json: yak.props.draft };
    });
    await yak.open('review-page/change');
    await file(page, service).getByRole('checkbox', { name: 'Viewed' }).click();

    await expect.poll(() => person).toBe(String(yak.props.auth.user.id));
});

test('questions that did not load can be read again', async ({ yak, page }) => {
    yak.answer('GET', `${address}/questions`, { status: 422, json: {} });
    await yak.open('review-page/change');
    await page.getByTestId('review-about-tab-questions').click();
    await expect(page.getByRole('alert')).toContainText('Yak could not load your questions.');

    keepQuestions(yak);
    await page.getByRole('button', { name: 'Try again' }).click();
    await expect(page.getByTestId('review-questions-empty')).toBeVisible();
});

test('without a connection a question waits and goes out when it is back, and typing runs no key of the page', async ({ yak, page, context }) => {
    keepQuestions(yak);
    await yak.open('review-page/change');
    await line(page, service, 17).click();
    await context.setOffline(true);
    await expect(page.getByTestId('review-spot')).toContainText('You are offline.');
    await page.getByLabel('Comment', { exact: true }).pressSequentially('vn? Which zone');
    await expect(file(page, service).getByRole('checkbox', { name: 'Viewed' })).not.toBeChecked();
    await page.keyboard.press('Tab');
    await page.getByTestId('review-comment-editor').getByRole('button', { name: 'Ask Yak', exact: true }).press('Enter');
    await expect(file(page, service).getByTestId('review-question-unsent')).toContainText('You are offline');

    await context.setOffline(false);
    expect((await posted(yak)).body.question).toBe('vn? Which zone');
    await expect(file(page, service).getByTestId('review-question')).toContainText('vn? Which zone');
});

test('on a phone the editor is a sheet from the bottom, with the line in view above it', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    keepQuestions(yak);
    await yak.open('review-page/change');
    await page.getByTestId('review-tab-files').click();
    await line(page, service, 17).click();

    const sheet = page.getByRole('dialog');
    await expect(sheet.getByRole('button', { name: 'Ask Yak', exact: true })).toBeVisible();
    await expect(sheet.getByLabel('The lines')).toBeVisible();
    // Between the sticky header of its file and the sheet.
    const bottomOf = async () => ((await file(page, service).locator('header').boundingBox())?.y ?? 0) + ((await file(page, service).locator('header').boundingBox())?.height ?? 0);
    await expect.poll(async () => {
        const at = (await line(page, service, 17).boundingBox())?.y ?? 0;

        return at >= (await bottomOf()) - 1 && at < ((await sheet.boundingBox())?.y ?? 0);
    }).toBe(true);
    await sheet.getByRole('button', { name: 'Why is this needed?' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(file(page, service).getByTestId('review-question')).toBeVisible();
});
