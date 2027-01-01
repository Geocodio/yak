import type { Page } from 'playwright/test';
import { connect, expect, test, type Yak } from '../support/yak.ts';

type Props = Record<string, any>;

const address = '/reviews/acme/plants-web/41';
const head = 'c3f0a1b2c3d4e5f60718293a4b5c6d7e8f901234';
const middle = 'b2e0a1b2c3d4e5f60718293a4b5c6d7e8f901234';
const service = 'app/Services/WateringSchedule.php';

const pullOf = (props: Props): Props => props.pull.data.pull;
const file = (page: Page, path: string) => page.locator(`[data-review-file="${path}"]`);
const line = (page: Page, path: string, number: number) => file(page, path).getByTestId(`diff-line-new-${number}`);

/** The server keeps the draft as the real one does: each answer is the whole draft, and a reload has it too. */
function keepDraft(yak: Yak, state = 'saved'): void {
    const draft = (): Props => yak.props.draft;
    yak.answer('PUT', new RegExp(`^${address}/comments/[^/]+$`), ({ path, body }) => {
        const id = path.split('/').at(-1);
        const comment = { id, place: body.place, startLine: body.start_line, headSha: body.head_sha, body: body.body, quote: body.quote, state: body.is_kept || !body.place.startsWith('code:') ? 'kept' : state, error: null };
        draft().comments = [...draft().comments.filter((one: Props) => one.id !== id), comment];

        return { json: draft() };
    });
    yak.answer('DELETE', new RegExp(`^${address}/comments/[^/]+$`), ({ path }) => {
        draft().comments = draft().comments.filter(({ id }: Props) => id !== path.split('/').at(-1));

        return { json: draft() };
    });
    yak.answer('PUT', `${address}/viewed`, ({ body }) => {
        const viewed = { ...draft().viewed };
        body.paths.forEach((path: string) => (body.is_viewed ? (viewed[path] = 'viewed') : delete viewed[path]));
        draft().viewed = viewed;

        return { json: draft() };
    });
}

/** A job that is over by the time the page reads it. */
function finishRun(yak: Yak, path: string, kind: string, run: Props): void {
    yak.answer('POST', `${address}/${path}`, () => {
        const started = { id: 900, kind, status: 'pending', message: null, result: null, startedAt: '2026-03-02T09:30:00Z', finishedAt: null };
        yak.props.actionRuns = { ...yak.props.actionRuns, [kind]: { ...started, ...run } };

        return { status: 202, json: started };
    });
}

/** What changed since a commit has its own answer. */
function serveRanges(yak: Yak): void {
    yak.answer('GET', `${address}/files`, ({ query }) => ({ json: yak.answers[query.from === undefined ? `${address}/files` : `${address}/range`] }));
}

test('several lines, a description line and an outcome become one review', async ({ yak, page }) => {
    await yak.open('review-page/change', (props: Props) => {
        props.next = { title: 'Return the next watering date', repo: 'acme/plants-api', number: 17, url: '/reviews/acme/plants-api/17' };
    });
    keepDraft(yak);
    finishRun(yak, 'submit', 'submit', { status: 'done', result: { event: 'REQUEST_CHANGES', url: 'https://github.com/acme/plants-web/pull/41#pullrequestreview-1', comments: 2 } });

    await line(page, service, 15).click();
    await line(page, service, 17).click({ modifiers: ['Shift'] });
    await expect(page.getByTestId('review-spot')).toContainText('Lines 15 to 17');
    await page.keyboard.type('Use the time zone of the owner.');
    await page.keyboard.press('Control+Enter');
    expect((await yak.waitForSent('PUT', new RegExp('/comments/'))).body).toMatchObject({ place: `code:${service}:RIGHT:17`, start_line: 15, head_sha: head, is_kept: false });
    await expect(file(page, service).getByTestId('review-draft-comment')).toContainText('Also in your draft on GitHub');

    await page.getByTestId('review-about-tab-pr').click();
    await page.getByTestId('annotated-text').getByText('Text messages.').click();
    await page.keyboard.type('Say when they come.');
    await page.getByRole('button', { name: 'Add to review' }).first().click();
    expect((await yak.waitForSent('PUT', new RegExp('/comments/'), 2)).body).toMatchObject({ place: 'pr:8', quote: 'Text messages.', is_kept: true });

    await page.getByTestId('review-finish-button').click();
    await expect(page.getByTestId('review-finish-comments').getByRole('listitem')).toHaveCount(2);
    await page.getByLabel('A message for Noor').fill('Almost there.');
    await page.getByText('Request changes', { exact: true }).click();
    await page.keyboard.press('Control+Shift+Enter');
    expect((await yak.waitForSent('POST', `${address}/submit`)).body).toEqual({ event: 'REQUEST_CHANGES', message: 'Almost there.', head_sha: head });
    await expect(page.getByTestId('review-sent')).toContainText('Changes requested');
    await expect(page.getByTestId('review-sent')).toContainText('Noor sees it on GitHub, with 2 comments.');
    await expect(page.getByRole('link', { name: 'Next: Return the next watering date' })).toHaveAttribute('href', '/reviews/acme/plants-api/17');
});

test('a comment on very long lines goes to the server with a shorter quote', async ({ yak, page }) => {
    await yak.open('review-page/change', undefined, undefined, (saved) => {
        const long = (saved.answers as Props)[`${address}/files`].data.files.find(({ path }: Props) => path === service);
        long.patch = long.patch.replace('isSameDay', '\u{1F331}'.repeat(5200));
    });
    keepDraft(yak);
    await line(page, service, 17).click();
    await page.keyboard.press('Control+g');
    await page.keyboard.press('Control+Enter');
    const { body } = await yak.waitForSent('PUT', new RegExp('/comments/'));
    expect([...body.quote]).toHaveLength(5000);
    expect(body.quote.isWellFormed()).toBe(true);
    expect([...body.body].filter((letter) => letter === '\u{1F331}'), 'the suggestion has the whole line').toHaveLength(5200);
});

test('a review that GitHub refuses keeps everything, and goes out on the next try', async ({ yak, page }) => {
    await yak.open('review-page/change', (props: Props) => {
        props.draft.comments = [{ id: 'PRRC_1', place: `code:${service}:RIGHT:18`, startLine: null, body: 'Started on GitHub.', quote: null, state: 'saved', error: null }];
    });
    finishRun(yak, 'submit', 'submit', { status: 'failed', message: 'GitHub is down.' });
    await expect(file(page, service).getByTestId('review-draft-comment')).toContainText('Started on GitHub.');

    await page.getByTestId('review-finish-button').click();
    await page.getByLabel('A message for Noor').fill('Please look again.');
    await page.getByTestId('review-send').click();
    await expect(page.getByTestId('job-failure')).toContainText('GitHub is down.');
    await expect(page.getByLabel('A message for Noor')).toHaveValue('Please look again.');
    await expect(page.getByTestId('review-finish-comments')).toContainText('Started on GitHub.');

    finishRun(yak, 'submit', 'submit', { id: 900, status: 'done', result: { event: 'COMMENT', url: null, comments: 1 } });
    await page.getByRole('button', { name: 'Retry' }).click();
    await expect(page.getByTestId('review-sent')).toContainText('Comments sent');
});

test('a deletion that GitHub did not take is tried again as a deletion', async ({ yak, page }) => {
    await yak.open('review-page/change', (props: Props) => {
        props.draft.comments = [{ id: 'PRRC_1', place: `code:${service}:RIGHT:18`, startLine: null, body: 'Not needed.', quote: null, state: 'delete_failed', error: 'GitHub did not delete this comment.' }];
    });
    keepDraft(yak);
    const comment = file(page, service).getByTestId('review-draft-comment');
    await expect(comment).toContainText('Not deleted');
    await comment.getByRole('button', { name: 'Try again' }).click();
    await yak.waitForSent('DELETE', `${address}/comments/PRRC_1`);
    await expect(comment).toHaveCount(0);
});

test('without a connection a comment waits in the browser, also through a reload', async ({ yak, page, context }) => {
    await yak.open('review-page/change');
    keepDraft(yak);
    await line(page, service, 17).click();
    await context.setOffline(true);
    await expect(page.getByTestId('review-offline')).toBeVisible();
    await page.keyboard.type('Which time zone?');
    await page.keyboard.press('Control+Enter');
    await expect(file(page, service).getByTestId('review-draft-comment')).toHaveAttribute('data-state', 'saving');
    expect(yak.sentTo('PUT', new RegExp('/comments/'))).toHaveLength(0);
    await page.getByTestId('review-finish-button').click();
    await expect(page.getByTestId('review-send')).toBeDisabled();

    // A page that Playwright loads again starts online, so the comment goes out right after the reload.
    await page.reload();
    await context.setOffline(false);
    const comment = file(page, service).getByTestId('review-draft-comment');
    expect((await yak.waitForSent('PUT', new RegExp('/comments/'))).body).toMatchObject({ body: 'Which time zone?' });
    await expect(comment).toHaveAttribute('data-state', 'saved');
});

test('two tabs of one review keep the comments of both', async ({ yak, page, context, live }) => {
    const beside = await connect(context, live);
    await yak.open('review-page/change');
    await beside.open('review-page/change');
    [yak, beside].forEach((one) => keepDraft(one));
    await context.setOffline(true);
    const write = async (at: Page, number: number, text: string) => {
        await expect(at.getByTestId('review-offline')).toBeVisible();
        await line(at, service, number).click();
        await at.getByLabel('Comment', { exact: true }).fill(text);
        await at.keyboard.press('Control+Enter');
    };

    await write(page, 17, 'From the first tab');
    await expect(file(beside.page, service).getByTestId('review-draft-comment')).toContainText('From the first tab');
    await write(beside.page, 18, 'From the second tab');
    await expect(file(page, service).getByTestId('review-draft-comment')).toHaveCount(2);

    await context.setOffline(false);
    await expect(page.locator('[data-testid="review-draft-comment"][data-state="saving"]')).toHaveCount(0);
    const bodies = [yak, beside].flatMap((one) => one.sentTo('PUT', new RegExp('/comments/')).map(({ body }) => body.body));
    expect([...new Set(bodies)].sort()).toEqual(['From the first tab', 'From the second tab']);
});

test('a change says whose page it is, and one that is refused for that stays', async ({ yak, page }) => {
    let person: string | undefined;
    await yak.open('review-page/change');
    yak.answer('PUT', new RegExp('/comments/'), (_sent, headers) => {
        person = headers['x-ask-person'];

        return { status: 409, json: { message: 'Conflict' } };
    });
    await line(page, service, 17).click();
    await page.keyboard.type('Which time zone?');
    await page.keyboard.press('Control+Enter');

    await expect(file(page, service).getByTestId('review-draft-comment')).toContainText('Somebody else signed in in this browser.');
    await expect(file(page, service).getByTestId('review-draft-comment')).toContainText('Which time zone?');
    expect(person).toBe(String(yak.props.auth.user.id));
});

test('a comment goes out again after a server error and after a lost connection', async ({ yak, page }) => {
    await yak.open('review-page/change');
    yak.answer('PUT', new RegExp('/comments/'), { status: 503, json: { message: 'Busy.' } });
    let lost = 0;
    await line(page, service, 17).click();
    await page.keyboard.type('Which time zone?');
    await page.keyboard.press('Control+Enter');
    const { path } = await yak.waitForSent('PUT', new RegExp('/comments/'));
    const comment = file(page, service).getByTestId('review-draft-comment');
    await expect(comment).toHaveAttribute('data-state', 'saving');

    await page.route(`**${path}`, (route) => {
        lost += 1;

        return route.abort();
    }, { times: 1 });
    await expect.poll(async () => {
        await page.clock.runFor(5000);

        return lost;
    }).toBe(1);
    await expect(comment).toHaveAttribute('data-state', 'saving');

    keepDraft(yak);
    const sent = yak.sentTo('PUT', path).length;
    await expect.poll(async () => {
        await page.clock.runFor(5000);

        return yak.sentTo('PUT', path).length;
    }).toBe(sent + 1);
    await expect(comment).toHaveAttribute('data-state', 'saved');
    await expect(comment).toHaveCount(1);
});

test('sending waits for the comments, and stops when one is refused', async ({ yak, page }) => {
    await yak.open('review-page/change');
    finishRun(yak, 'submit', 'submit', { status: 'done', result: { event: 'COMMENT', url: null, comments: 1 } });
    let answerComment = (): void => {};
    const wait = new Promise<void>((resolve) => (answerComment = resolve));
    yak.answer('PUT', new RegExp('/comments/'), async () => {
        await wait;

        return { status: 422, json: { message: 'This comment is too long.' } };
    });
    await line(page, service, 17).click();
    await page.keyboard.type('Which time zone?');
    await page.keyboard.press('Control+Enter');
    await yak.waitForSent('PUT', new RegExp('/comments/'));
    await page.getByTestId('review-finish-button').click();
    await page.getByTestId('review-send').click();
    await expect(page.getByTestId('review-send')).toBeDisabled();
    expect(yak.sentTo('POST', `${address}/submit`)).toHaveLength(0);

    answerComment();
    await expect(page.getByTestId('job-failure')).toContainText('One of your comments is not saved. Change it, delete it or try again.');
    expect(yak.sentTo('POST', `${address}/submit`)).toHaveLength(0);

    // The next try of the comment is slow too, and the review follows it.
    let saveComment = (): void => {};
    const slow = new Promise<void>((resolve) => (saveComment = resolve));
    const save = yak.props.draft;
    yak.answer('PUT', new RegExp('/comments/'), async ({ path, body }) => {
        await slow;
        save.comments = [{ id: path.split('/').at(-1), place: body.place, startLine: null, headSha: body.head_sha, body: body.body, quote: body.quote, state: 'saved', error: null }];

        return { json: save };
    });
    await page.keyboard.press('Escape');
    await file(page, service).getByTestId('review-draft-comment').getByRole('button', { name: 'Try again' }).click();
    await yak.waitForSent('PUT', new RegExp('/comments/'), 2);
    await page.getByTestId('review-finish-button').click();
    await page.getByTestId('review-send').click();
    await expect(page.getByTestId('review-send')).toBeDisabled();
    expect(yak.sentTo('POST', `${address}/submit`)).toHaveLength(0);
    saveComment();
    await yak.waitForSent('POST', `${address}/submit`);
    await expect(page.getByTestId('review-sent')).toContainText('Comments sent');
});

test('a comment can change and go, and a refused one says why', async ({ yak, page }) => {
    await yak.open('review-page/change', (props: Props) => {
        props.draft.comments = [{ id: 'PRRC_1', place: `code:${service}:RIGHT:18`, startLine: null, body: 'Old words', quote: null, state: 'saved', error: null }];
    });
    keepDraft(yak);
    const comment = file(page, service).getByTestId('review-draft-comment');
    await comment.getByRole('button', { name: 'Change this comment' }).click();
    await page.getByLabel('Comment', { exact: true }).fill('New words');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    expect(await yak.waitForSent('PUT', `${address}/comments/PRRC_1`)).toMatchObject({ body: { body: 'New words' } });

    yak.answer('PUT', `${address}/comments/PRRC_1`, { status: 422, json: { message: 'This comment is too long.' } });
    await comment.getByRole('button', { name: 'Change this comment' }).click();
    await page.getByLabel('Comment', { exact: true }).fill('Longer words');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(comment.getByRole('alert')).toContainText('This comment is too long.');
    await expect(comment).toContainText('Longer words');

    await comment.getByRole('button', { name: 'Delete this comment' }).click();
    await yak.waitForSent('DELETE', `${address}/comments/PRRC_1`);
    await expect(comment).toHaveCount(0);
});

test('an open editor stays with its comment when another one goes, and when GitHub names it', async ({ yak, page }) => {
    const written = (id: string, body: string, place = `code:${service}:RIGHT:18`) => ({ id, place, startLine: null, body, quote: null, state: 'saved', error: null });
    await yak.open('review-page/change', (props: Props) => {
        props.draft.comments = [written('PRRC_1', 'First'), written('own-2', 'Second'), written('own-3', 'On the text', 'pr:8'), written('PRRC_4', 'Also on the text', 'pr:8'), written('PRRC_5', 'Early', 'video:5'), written('PRRC_6', 'Later', 'video:9')];
    });
    keepDraft(yak);

    const code = file(page, service).getByTestId('review-draft-comment');
    await code.nth(1).getByRole('button', { name: 'Change this comment' }).click();
    await page.getByLabel('Comment', { exact: true }).fill('Second, longer');
    yak.props.draft.comments = yak.props.draft.comments.slice(1).map((comment: Props) => ({ ...comment, id: comment.id.replace('own-', 'PRRC_') }));
    await page.clock.runFor(31_000);
    await expect(code).toHaveCount(1);
    await expect(page.getByLabel('Comment', { exact: true })).toHaveValue('Second, longer');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    expect((await yak.waitForSent('PUT', `${address}/comments/PRRC_2`)).body).toMatchObject({ body: 'Second, longer' });

    await page.getByTestId('review-about-tab-pr').click();
    const text = page.getByTestId('annotated-text').getByTestId('review-draft-comment');
    await text.nth(1).getByRole('button', { name: 'Change this comment' }).click();
    await text.nth(0).getByRole('button', { name: 'Delete this comment' }).click();
    await expect(text).toHaveCount(1);
    await expect(page.getByLabel('Comment', { exact: true })).toHaveValue('Also on the text');
    await text.getByRole('button', { name: 'Cancel' }).click();

    await page.getByTestId('review-tab-video').click();
    const video = page.getByTestId('review-video').getByTestId('review-draft-comment');
    await video.nth(1).getByRole('button', { name: 'Change this comment' }).click();
    await video.nth(0).getByRole('button', { name: 'Delete this comment' }).click();
    await expect(video).toHaveCount(1);
    await expect(page.getByLabel('Comment', { exact: true })).toHaveValue('Later');
});

test('a comment keeps its commit and whether GitHub has its line, when it is changed or tried again', async ({ yak, page }) => {
    await yak.open('review-page/change', (props: Props) => {
        props.draft.comments = [{ id: 'own-1', place: `code:${service}:RIGHT:18`, startLine: null, headSha: middle, body: 'On an older commit', quote: null, state: 'failed', error: 'GitHub is down.' }];
    });
    keepDraft(yak);
    const comment = file(page, service).getByTestId('review-draft-comment');
    await comment.getByRole('button', { name: 'Try again' }).click();
    expect((await yak.waitForSent('PUT', `${address}/comments/own-1`)).body).toMatchObject({ head_sha: middle, page_sha: head, is_kept: false });
    await expect(comment).toHaveAttribute('data-state', 'saved');
    await comment.getByRole('button', { name: 'Change this comment' }).click();
    await page.getByLabel('Comment', { exact: true }).fill('Other words');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    expect((await yak.waitForSent('PUT', `${address}/comments/own-1`, 2)).body).toMatchObject({ head_sha: middle, body: 'Other words' });

    yak.answer('PUT', new RegExp('/comments/'), { status: 422, json: { message: 'No.' } });
    await page.getByRole('button', { name: 'Everything' }).click();
    await page.getByLabel('Filter files').fill('Owner');
    await page.getByRole('button', { name: 'Owner.php' }).click();
    await line(page, 'app/Models/Owner.php', 3).click();
    await page.keyboard.type('Kept');
    await page.keyboard.press('Control+Enter');
    const kept = file(page, 'app/Models/Owner.php').getByTestId('review-draft-comment');
    await expect(kept).toHaveAttribute('data-state', 'failed');
    await kept.getByRole('button', { name: 'Change this comment' }).click();
    await page.getByLabel('Comment', { exact: true }).fill('Still kept');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect.poll(() => yak.sentTo('PUT', new RegExp('/comments/')).at(-1)?.body).toMatchObject({ body: 'Still kept', is_kept: true });
});

test('V and N go through the files, and stay letters in a text field', async ({ yak, page }) => {
    await yak.open('review-page/change');
    keepDraft(yak);
    const first = page.getByTestId('review-file').first();
    await expect(first).toBeVisible();
    await page.keyboard.press('v');
    expect((await yak.waitForSent('PUT', `${address}/viewed`)).body).toEqual({ paths: ['app/Console/Commands/SendWateringRemindersCommand.php'], is_viewed: true });
    await expect(page.getByTestId('changes-viewed-progress')).toContainText('1 of 8 viewed');
    await expect(first.getByRole('button', { name: /^Open/ })).toBeVisible();

    await page.keyboard.press('n');
    await expect(page.locator('[data-testid="review-tree-file"][aria-current]')).toHaveAttribute('title', 'app/Models/Plant.php');

    await page.keyboard.press('/');
    await page.keyboard.type('nv');
    await expect(page.getByLabel('Filter files')).toHaveValue('nv');
    expect(yak.sentTo('PUT', `${address}/viewed`)).toHaveLength(1);
});

test('a whole group is viewed at once, and a failure on GitHub offers another try', async ({ yak, page }) => {
    await yak.open('review-page/change');
    keepDraft(yak);
    await page.getByRole('checkbox', { name: 'App code: mark as viewed' }).click();
    expect((await yak.waitForSent('PUT', `${address}/viewed`)).body.paths).toHaveLength(3);

    yak.props.draft.viewedError = 'GitHub is down.';
    await page.clock.runFor(31_000);
    await expect(page.getByText('GitHub did not save which files you viewed.')).toBeVisible();
    await page.getByRole('button', { name: 'Try again' }).click();
    await yak.waitForSent('PUT', `${address}/viewed`, 2);
});

test('after an earlier review only the new commits show, with everything one click away', async ({ yak, page }) => {
    serveRanges(yak);
    await yak.open('review-page/change', (props: Props) => {
        pullOf(props).lastReview = { sha: middle, state: 'changes_requested', at: '2026-02-27T09:30:00Z', url: 'https://github.com/acme/plants-web/pull/41#pullrequestreview-1' };
    });
    await expect(page.getByTestId('review-before')).toContainText('You asked for changes 3 days ago. 1 new commit since then.');
    await expect(page.getByTestId('review-file')).toHaveCount(1);
    expect((await yak.waitForSent('GET', `${address}/files`, 2)).query).toMatchObject({ head, from: middle });

    await page.getByRole('button', { name: 'Show everything' }).click();
    await expect(page.getByTestId('review-file')).toHaveCount(8);

    await page.keyboard.press('c');
    await page.getByRole('menuitemcheckbox', { name: /Show the next watering/ }).or(page.getByRole('menuitem', { name: /Show the next watering/ })).click();
    await expect(page.getByTestId('review-commits')).toContainText('Show the next watering');
});

test('a link to a line opens it, also when the new commits leave it out', async ({ yak, page }) => {
    const last = 'tests/Feature/SendWateringRemindersTest.php';
    serveRanges(yak);
    await yak.open('review-page/change', (props: Props) => {
        pullOf(props).lastReview = { sha: middle, state: 'changes_requested', at: '2026-02-27T09:30:00Z', url: 'https://github.com/acme/plants-web/pull/41#pullrequestreview-1' };
    }, `${address}?${new URLSearchParams({ file: last, line: '5' })}`);

    await expect(page.getByTestId('review-file')).toHaveCount(8);
    await expect(line(page, last, 5)).toBeInViewport();
});

test('the new commits say when GitHub left files out', async ({ yak, page }) => {
    serveRanges(yak);
    await yak.open('review-page/change', (props: Props) => {
        pullOf(props).lastReview = { sha: middle, state: 'changes_requested', at: '2026-02-27T09:30:00Z', url: 'https://github.com/acme/plants-web/pull/41#pullrequestreview-1' };
    }, undefined, (saved) => {
        (saved.answers as Props)[`${address}/range`].data.isTruncated = true;
    });
    await page.getByTestId('review-truncated').getByRole('button', { name: 'Show everything' }).click();
    await expect(page.getByTestId('review-file')).toHaveCount(8);
    await expect(page.getByTestId('review-truncated')).toHaveCount(0);
});

test('the new commits say when GitHub cut the list of all files', async ({ yak, page }) => {
    serveRanges(yak);
    await yak.open('review-page/change', (props: Props) => {
        pullOf(props).lastReview = { sha: middle, state: 'changes_requested', at: '2026-02-27T09:30:00Z', url: 'https://github.com/acme/plants-web/pull/41#pullrequestreview-1' };
    }, undefined, (saved) => {
        const { data } = (saved.answers as Props)[`${address}/files`];
        const [changed] = (saved.answers as Props)[`${address}/range`].data.files;
        data.files = data.files.filter(({ path }: Props) => path !== changed.path);
        data.isTruncated = true;
    });
    await expect(page.getByTestId('review-truncated')).toBeVisible();
    await expect(page.getByTestId('review-file')).toHaveCount(0);
});

test('the new commits wait for the list of all files, and offer another try when that failed', async ({ yak, page }) => {
    let whole: Props = { state: 'unreachable', data: null, updatedAt: null, error: null };
    yak.answer('GET', `${address}/files`, ({ query }) => ({ json: query.from === undefined ? whole : yak.answers[`${address}/range`] }));
    await yak.open('review-page/change', (props: Props) => {
        pullOf(props).lastReview = { sha: middle, state: 'changes_requested', at: '2026-02-27T09:30:00Z', url: 'https://github.com/acme/plants-web/pull/41#pullrequestreview-1' };
    });
    await expect(page.getByText('The files did not load')).toBeVisible();

    // The job for a large pull request can run for a minute.
    whole = { ...whole, state: 'loading' };
    await page.getByRole('button', { name: 'Try again' }).click();
    await yak.waitForSent('GET', `${address}/files`, 3);
    for (let asked = 0; asked < 20; asked++) {
        const count = yak.sentTo('GET', `${address}/files`).length;
        await page.clock.runFor(1500);
        await yak.waitForSent('GET', `${address}/files`, count + 1);
    }
    await expect(page.getByText('The files did not load')).toHaveCount(0);
    whole = yak.answers[`${address}/files`];
    await page.clock.runFor(1500);
    await expect(page.getByTestId('review-file')).toHaveCount(1);
});

test('after a force push the page says so and shows everything', async ({ yak, page }) => {
    await yak.open('review-page/change', (props: Props) => {
        pullOf(props).lastReview = { sha: 'd'.repeat(40), state: 'approved', at: '2026-02-27T09:30:00Z', url: 'https://github.com/acme/plants-web/pull/41' };
    });
    await expect(page.getByTestId('review-rewritten')).toBeVisible();
    await expect(page.getByTestId('review-file')).toHaveCount(8);
});

test('new commits and a merge while reading change nothing until the person asks', async ({ yak, page }) => {
    await yak.open('review-page/change');
    await line(page, service, 17).click();
    await page.keyboard.type('Half a comment');
    const pull = pullOf(yak.props);
    pull.commits = [...pull.commits, { sha: 'e'.repeat(40), title: 'Fix the day', at: '2026-03-02T09:00:00Z', author: 'Noor Sand', parentSha: head }];
    pull.headSha = 'e'.repeat(40);
    pull.state = 'merged';
    await page.clock.runFor(31_000);
    await expect(page.getByTestId('review-new-commits')).toContainText('Noor pushed 1 commit while you read. Your comments are kept.');
    await expect(page.getByTestId('review-closed')).toContainText('This pull request was merged while you read.');
    await expect(page.getByLabel('Comment', { exact: true })).toHaveValue('Half a comment');
    expect(yak.sentTo('GET', `${address}/files`).every(({ query }) => query.head === head)).toBe(true);

    await page.getByRole('button', { name: 'Show them' }).click();
    await expect.poll(() => yak.sentTo('GET', `${address}/files`).at(-1)?.query.head).toBe('e'.repeat(40));
    await line(page, service, 17).click();
    await expect(page.getByLabel('Comment', { exact: true })).toHaveValue('Half a comment');
});

test('a finding of Yak goes into the review or away', async ({ yak, page }) => {
    await yak.open('review-page/change', (props: Props) => {
        props.yakReview.findings[0].sha = middle;
    });
    keepDraft(yak);
    await page.getByTestId('review-about-tab-yak').click();
    await page.getByTestId('review-yak').getByRole('button', { name: /another time zone/ }).click();
    const finding = page.getByTestId('review-finding');
    await expect(finding).toBeInViewport();
    expect(await page.evaluate(() => document.documentElement.scrollHeight - window.innerHeight), 'only the panes scroll').toBe(0);
    await finding.getByRole('button', { name: 'Add to review' }).click();
    expect((await yak.waitForSent('PUT', new RegExp('/comments/'))).body).toMatchObject({ place: `code:${service}:RIGHT:17`, head_sha: middle, body: 'People in another time zone get it on the wrong day.\n\nThe day is compared in the time zone of the server.' });

    yak.answer('POST', new RegExp('/rating$'), () => {
        yak.props.yakReview.findings[0].isOpen = false;
    });
    await finding.getByRole('button', { name: 'Not a problem' }).click();
    await expect(finding).toHaveCount(0);
    await expect(page.getByTestId('review-yak')).toContainText('Settled');
});

test('a suggestion starts from the lines, and hidden lines open with a key', async ({ yak, page }) => {
    await yak.open('review-page/change');
    keepDraft(yak);
    await line(page, service, 17).click();
    await page.keyboard.press('Control+g');
    await expect(page.getByLabel('Comment', { exact: true })).toHaveValue(/^```suggestion\n.*isSameDay.*\n```$/s);
    await page.getByRole('button', { name: 'Cancel' }).click();

    await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
    await expect(line(page, 'app/Models/Plant.php', 1)).toHaveCount(0);
    await page.keyboard.press('Alt+e');
    await expect(line(page, 'app/Models/Plant.php', 1)).toBeVisible();
    await page.keyboard.press('i');
    await expect(page.getByTestId('review-finding')).toHaveCount(0);
    await page.keyboard.press('.');
    await expect(page.getByTestId('review-files').getByRole('button', { name: 'Leave the full window' })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('button', { name: 'Leave the full window' })).toHaveCount(0);
});

test('a file outside the change opens from Everything and takes a comment', async ({ yak, page }) => {
    await yak.open('review-page/change');
    keepDraft(yak);
    await page.getByRole('button', { name: 'Everything' }).click();
    await page.getByLabel('Filter files').fill('Owner');
    await page.getByRole('button', { name: 'Owner.php' }).click();
    await expect(page.getByText('This pull request does not change this file.')).toBeVisible();
    await line(page, 'app/Models/Owner.php', 3).click();
    await page.keyboard.type('This needs the time zone.');
    await page.keyboard.press('Control+Enter');
    expect((await yak.waitForSent('PUT', new RegExp('/comments/'))).body).toMatchObject({ place: 'code:app/Models/Owner.php:RIGHT:3', is_kept: true });
    await page.getByRole('button', { name: 'Back to the changes' }).click();
    await expect(page.getByTestId('review-file')).toHaveCount(8);
});

test('Everything fades in once, and not again when the filter starts or clears', async ({ yak, page }) => {
    await yak.open('review-page/change');
    await page.getByRole('button', { name: 'Everything' }).click();
    const tree = page.getByTestId('review-tree');
    await expect(tree.locator('.content-enter')).toHaveCount(1);
    await page.clock.fastForward(1000);

    await page.getByLabel('Filter files').fill('Owner');
    await expect(tree.getByRole('button', { name: 'Owner.php' })).toBeVisible();
    await expect(tree.locator('.content-enter')).toHaveCount(0);

    await page.getByLabel('Filter files').fill('');
    await expect(tree.getByRole('button', { name: 'Owner.php' })).toHaveCount(0);
    await expect(tree.locator('.content-enter')).toHaveCount(0);
});

test('a self-review saves the commit and asks who is next', async ({ yak, page }) => {
    await yak.open('review-page/own', (props: Props) => {
        pullOf(props).needsApproval = true;
        pullOf(props).reviewers = [];
        props.reviewers = [{ login: 'ida-berg', name: 'Ida Berg', avatarUrl: null, recentCommits: 12, waitingReviews: 1 }];
    });
    const at = new URL(page.url()).pathname;
    const sha = pullOf(yak.props).headSha;
    yak.answer('POST', `${at}/self-review`, () => {
        yak.props.draft.selfReview = { sha, at: '2026-03-02T09:30:00Z' };

        return { json: yak.props.draft };
    });
    yak.answer('POST', `${at}/reviewers`, () => {
        yak.props.actionRuns = { ask: { id: 7, kind: 'ask', status: 'done', message: null, result: { login: 'ida-berg' }, startedAt: '2026-03-02T09:30:00Z', finishedAt: '2026-03-02T09:30:01Z' } };

        return { status: 202, json: { ...yak.props.actionRuns.ask, status: 'pending' } };
    });

    await page.getByRole('button', { name: 'Finish self-review' }).click();
    await page.getByRole('button', { name: 'It is good' }).click();
    expect((await yak.waitForSent('POST', `${at}/self-review`)).body).toEqual({ head_sha: sha });
    const next = page.getByTestId('review-next-step');
    await expect(next).toContainText('Self-review saved');
    await expect(next).toContainText('needs the approval of another person before it can merge.');
    await expect(next.getByRole('button', { name: 'Merge it now' })).toHaveCount(0);
    await next.getByText('Ida Berg').click();
    await next.getByRole('button', { name: 'Ask Ida for a review' }).click();
    await expect(next).toContainText('Ida Berg gets the question on GitHub.');
});

test('the fixes of a self-review go to the thread of the pull request', async ({ yak, page }) => {
    await yak.open('review-page/own');
    const at = new URL(page.url()).pathname;
    yak.answer('POST', `${at}/fixes`, { status: 422, json: { message: 'The thread is archived.' } });
    await page.getByRole('button', { name: 'Finish self-review' }).click();
    await expect(page.getByRole('button', { name: 'Ask Yak to fix this' })).toBeDisabled();
    await page.getByLabel('Something to fix').fill('Use bigger photos.');
    await page.getByRole('button', { name: 'Ask Yak to fix this' }).click();
    await expect(page.getByTestId('job-failure')).toContainText('The thread is archived.');
    await expect(page.getByLabel('Something to fix')).toHaveValue('Use bigger photos.');
    const first = (await yak.waitForSent('POST', `${at}/fixes`)).body;
    expect(first).toMatchObject({ message: 'Use bigger photos.', send_key: expect.any(String) });

    await page.getByRole('button', { name: 'Ask Yak to fix this' }).click();
    expect((await yak.waitForSent('POST', `${at}/fixes`, 2)).body, 'the same points are the same request').toEqual(first);
    await expect(page.getByRole('button', { name: 'Ask Yak to fix this' })).toBeEnabled();
    await page.getByLabel('Something to fix').fill('Use bigger photos, please.');
    await page.getByRole('button', { name: 'Ask Yak to fix this' }).click();
    const third = (await yak.waitForSent('POST', `${at}/fixes`, 3)).body;
    expect(third.send_key).not.toBe(first.send_key);
    await expect(page.getByRole('button', { name: 'Ask Yak to fix this' })).toBeEnabled();

    // A comment from after that try is not in the first thread, so it has to go out as a new request.
    yak.props.draft.comments = [{ id: 'own-1', place: 'all', startLine: null, headSha: null, body: 'Also the names.', quote: null, state: 'kept', error: null }];
    await page.clock.runFor(31_000);
    await expect(page.getByTestId('review-finish-button')).toContainText('1');
    await page.getByRole('button', { name: 'Ask Yak to fix this' }).click();
    const fourth = (await yak.waitForSent('POST', `${at}/fixes`, 4)).body;
    expect(fourth).toMatchObject({ message: third.message, send_key: expect.not.stringMatching(third.send_key) });
    await expect(page.getByRole('button', { name: 'Ask Yak to fix this' })).toBeEnabled();

    // The server took the comments into the thread and only its answer got lost: still the same points.
    yak.props.draft.comments = [];
    await page.clock.runFor(31_000);
    await expect(page.getByTestId('review-finish-button')).not.toContainText('1');
    await page.getByRole('button', { name: 'Ask Yak to fix this' }).click();
    expect((await yak.waitForSent('POST', `${at}/fixes`, 5)).body).toEqual(fourth);
});

for (const [name, change, words] of [
    ['a person without GitHub', { state: 'ready', data: { access: 'needs_token', pull: null } }, 'Connect GitHub to review'],
    ['a pull request that is not there', { state: 'ready', data: { access: 'missing', pull: null } }, 'plants-web #41 is not there'],
    ['GitHub that does not answer', { state: 'unreachable', data: null }, 'The pull request did not load'],
] as const) {
    test(`${name} gets words and a way on`, async ({ yak, page }) => {
        await yak.open('review-page/change', (props: Props) => Object.assign(props.pull, change));
        await expect(page.getByTestId('review-unavailable')).toContainText(words);
    });
}

test('a pull request that GitHub did not answer about says that it is from an earlier read', async ({ yak, page }) => {
    await yak.open('review-page/change', (props: Props) => {
        props.pull.state = 'unreachable';
    });

    await expect(page.getByTestId('review-stale')).toContainText('GitHub did not answer');
    await expect(page.getByTestId('review-file')).toHaveCount(8);
    const { pathname } = new URL(page.url());
    const reads: string[] = [];
    page.on('request', (request) => {
        if (new URL(request.url()).pathname === pathname) {
            reads.push(new URL(request.url()).search);
        }
    });
    await page.getByTestId('review-stale').getByRole('button', { name: 'Try again' }).click();
    await expect.poll(() => reads).toEqual(['?retry=1']);

    // The slow poll reads the address again: `retry` must not have stayed in it.
    await expect.poll(async () => {
        await page.clock.runFor(31_000);

        return reads.length;
    }).toBeGreaterThan(1);
    expect(reads.slice(1)).not.toContain('?retry=1');
});

test('trying a Linear issue again keeps `retry` out of the address', async ({ yak, page }) => {
    await yak.open('review-page/change', (props: Props) => {
        props.issues.items[0] = { ...props.issues.items[0], state: 'unreachable', data: null };
    });
    await page.getByTestId('review-about-tab-PLANT-12').click();

    const { pathname } = new URL(page.url());
    const reads: string[] = [];
    page.on('request', (request) => {
        if (new URL(request.url()).pathname === pathname) {
            reads.push(new URL(request.url()).search);
        }
    });
    await page.getByRole('button', { name: 'Try again' }).click();
    await expect.poll(() => reads).toEqual(['?retry=1']);

    // The slow poll reads the address again.
    await expect.poll(async () => {
        await page.clock.runFor(31_000);

        return reads.length;
    }).toBeGreaterThan(1);
    expect(reads.slice(1)).not.toContain('?retry=1');
});

test('the page shows its shape until GitHub answered', async ({ yak, page }) => {
    let ready: Props | null = null;
    await yak.open('review-page/change', (props: Props) => {
        ready = { ...props.pull };
        Object.assign(props.pull, { state: 'loading', data: null });
    });
    await expect(page.getByTestId('review-loading')).toBeVisible();
    yak.props.pull = ready;
    await page.clock.runFor(2500);
    await expect(page.getByTestId('review-page')).toBeVisible();
});

test('a change without a thread, an issue or a description still opens, and takes an issue', async ({ yak, page }) => {
    await yak.open('review-page/change', (props: Props) => {
        props.issues.items = [];
        props.yakReview = null;
        props.video = null;
        pullOf(props).bodyHtml = '';
    });
    yak.answer('GET', `${address}/linear-issues`, { json: { state: 'ready', data: [{ identifier: 'PLANT-12', title: 'Remind people', url: '', stateName: 'In Review', stateType: 'started' }], updatedAt: null, error: null } });
    finishRun(yak, 'issue', 'link-issue', { status: 'failed', message: 'Linear refused it.' });
    await expect(page.getByTestId('review-about')).toContainText('Noor wrote nothing here.');
    await expect(page.getByTestId('review-tab-video')).toHaveCount(0);
    await page.getByTestId('review-about-tab-link').click();
    await page.getByLabel('Find a Linear issue').fill('remind');
    await page.clock.runFor(500);
    await page.getByRole('button', { name: /PLANT-12/ }).click();
    expect((await yak.waitForSent('POST', `${address}/issue`)).body).toEqual({ identifier: 'PLANT-12' });
    await expect(page.getByTestId('job-failure')).toContainText('Linear refused it.');
});

test('an issue that only Linear links can be unlinked', async ({ yak, page }) => {
    await yak.open('review-page/change', (props: Props) => {
        props.issues.items[0].origin = 'linear';
    });
    let tries = 0;
    yak.answer('DELETE', `${address}/issue`, () => {
        tries += 1;
        const run = { id: 900 + tries, kind: 'unlink-issue', status: 'pending', message: null, result: null, startedAt: '2026-03-02T09:30:00Z', finishedAt: null };
        yak.props.actionRuns = { 'unlink-issue': tries === 1 ? { ...run, status: 'failed', message: 'Linear refused it.' } : run };

        return { status: 202, json: run };
    });
    await page.getByRole('button', { name: 'More for PLANT-12' }).click();
    await page.getByRole('menuitem', { name: 'Unlink issue' }).click();
    expect((await yak.waitForSent('DELETE', `${address}/issue`)).body).toEqual({ identifier: 'PLANT-12' });
    await expect(page.getByTestId('job-failure')).toContainText('Linear refused it.');

    await page.getByRole('button', { name: 'Retry' }).click();
    await expect(page.getByTestId('pending-action')).toContainText('Unlinking the issue');
    await expect(page.getByRole('button', { name: 'More for PLANT-12' })).toBeDisabled();

    yak.props.actionRuns = { 'unlink-issue': { ...yak.props.actionRuns['unlink-issue'], status: 'done' } };
    yak.props.issues = { ...yak.props.issues, items: [] };
    await page.clock.runFor(16_000);
    await expect(page.getByTestId('review-link-issue')).toBeVisible();
});

test('an unlink that still runs after a reload keeps the other issue from being unlinked', async ({ yak, page }) => {
    await yak.open('review-page/change', (props: Props) => {
        const issue = { ...props.issues.items[0], origin: 'linear' };
        props.issues.items = [issue, { ...issue, identifier: 'PLANT-30' }];
        props.actionRuns = { 'unlink-issue': { id: 900, kind: 'unlink-issue', status: 'pending', message: null, result: { identifier: 'PLANT-12' }, startedAt: '2026-03-02T09:30:00Z', finishedAt: null } };
    });
    await expect(page.getByTestId('pending-action')).toContainText('Unlinking the issue');
    await page.getByTestId('review-about-tab-PLANT-30').click();
    await expect(page.getByRole('button', { name: 'More for PLANT-30' })).toBeDisabled();
    await expect(page.getByTestId('pending-action')).toHaveCount(0);
});

test('the page opens the issue that is there after a link, and after one of two is unlinked', async ({ yak, page }) => {
    let issue: Props = {};
    await yak.open('review-page/change', (props: Props) => {
        issue = { ...props.issues.items[0], origin: 'linear' };
        props.issues.items = [];
    });
    yak.answer('GET', `${address}/linear-issues`, { json: { state: 'ready', data: [{ identifier: 'PLANT-12', title: 'Remind people', url: '', stateName: 'In Review', stateType: 'started' }], updatedAt: null, error: null } });
    yak.answer('POST', `${address}/issue`, () => {
        yak.props.issues = { ...yak.props.issues, items: [issue, { ...issue, identifier: 'PLANT-30' }] };

        return { status: 202, json: { id: 900, kind: 'link-issue', status: 'pending', message: null, result: null, startedAt: '2026-03-02T09:30:00Z', finishedAt: null } };
    });
    await page.getByTestId('review-about-tab-link').click();
    await page.getByLabel('Find a Linear issue').fill('remind');
    await page.clock.runFor(500);
    await page.getByRole('button', { name: /PLANT-12/ }).click();
    await expect(page.getByTestId('review-about-tab-PLANT-12')).toHaveAttribute('aria-selected', 'true');

    yak.answer('DELETE', `${address}/issue`, () => {
        yak.props.issues = { ...yak.props.issues, items: [{ ...issue, identifier: 'PLANT-30' }] };

        return { status: 202, json: { id: 901, kind: 'unlink-issue', status: 'pending', message: null, result: null, startedAt: '2026-03-02T09:30:00Z', finishedAt: null } };
    });
    await page.getByRole('button', { name: 'More for PLANT-12' }).click();
    await page.getByRole('menuitem', { name: 'Unlink issue' }).click();
    await expect(page.getByTestId('review-about-tab-PLANT-30')).toHaveAttribute('aria-selected', 'true');
});

for (const [origin, reason] of [['text', 'The title, branch or description names this issue.'], ['thread', 'The thread of this pull request is linked to this issue.']]) {
    test(`an issue that the ${origin} links says where to unlink it`, async ({ yak, page }) => {
        await yak.open('review-page/change', (props: Props) => {
            props.issues.items[0].origin = origin;
        });
        await page.getByRole('button', { name: 'More for PLANT-12' }).click();
        await expect(page.getByRole('menuitem', { name: 'Unlink issue' })).toHaveAttribute('aria-disabled', 'true');
        await expect(page.getByRole('menuitem', { name: 'Unlink issue' })).toContainText(reason);
    });
}

test('300 files open without drawing them all', async ({ yak, page }) => {
    await yak.open('review-page/change', undefined, undefined, (saved) => {
        const { data } = saved.answers?.[`${address}/files`] ?? {};
        const sample = data.files[0];
        data.files = Array.from({ length: 300 }, (_, index) => ({ ...sample, path: `app/Part${index % 12}/File${index}.php` }));
    });
    await expect(page.getByTestId('review-file')).toHaveCount(300);
    expect(await page.getByTestId('changes-diff-viewer').count()).toBeLessThan(30);
    await page.getByLabel('Filter files').fill('File299');
    await page.getByTestId('review-tree-file').click();
    await expect(line(page, 'app/Part11/File299.php', 1)).toBeInViewport();
});

test('a phone opens on About and reviews from sheets', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await yak.open('review-page/change');
    keepDraft(yak);
    await expect(page.getByTestId('review-tab-about')).toHaveAttribute('aria-selected', 'true');
    await page.getByTestId('annotated-text').getByText('Off by default').click();
    await expect(page.getByRole('dialog', { name: 'PLANT-12' })).toBeVisible();
    await page.getByLabel('Comment', { exact: true }).fill('And for all plants?');
    await page.getByRole('button', { name: 'Add to review' }).click();
    expect((await yak.waitForSent('PUT', new RegExp('/comments/'))).body.place).toBe('issue:PLANT-12:6');

    await page.getByTestId('review-tab-files').click();
    await page.getByRole('button', { name: 'Next file' }).click();
    await page.getByRole('button', { name: 'List of files' }).click();
    await expect(page.getByRole('dialog', { name: 'Files' })).toBeVisible();
    await page.getByRole('dialog').getByTestId('review-tree-file').filter({ hasText: 'WateringSchedule.php' }).click();
    await expect(file(page, service)).toBeInViewport();
    await page.getByTestId('review-finish-button').click();
    await expect(page.getByRole('dialog', { name: 'Your review' })).toContainText('And for all plants?');
});
