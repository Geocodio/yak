import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Page } from 'playwright/test';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';

type Props = Record<string, any>;

const address = '/reviews/acme/plants-web/41';
const copyOrigin = 'https://t-plants.yak.example.com';
const notesScript = readFileSync(join(import.meta.dirname, '../../../public/yak-notes.js'), 'utf8');
const plantPage = '<!DOCTYPE html><html><head><script src="/yak-notes.js" data-yak-parent="http://yak.test"></script></head>'
    + '<body style="font:16px sans-serif;padding:24px"><h1>Monstera</h1><p id="next">Water it tomorrow</p><button onclick="document.getElementById(\'more\').hidden = false">Settings</button><label id="more" hidden><input type="checkbox"> Remind me</label></body></html>';

const frame = (page: Page) => page.frameLocator('[data-testid="review-app-frame"]');
const tab = (page: Page, key: string) => page.getByTestId(`review-tab-${key}`);
const sentToApp = (yak: Yak) => yak.sent.filter(({ method, path }) => method !== 'GET' && (path.startsWith(`${address}/app`) || path === `${address}/video`));

/** The server of a copy, its questions and its comments. `state` is what it says about the copy. */
function answerForApp(yak: Yak, state: Props): void {
    const asked: Props[] = [];
    yak.answer('GET', `${address}/app`, () => ({ json: state }));
    yak.answer('GET', `${address}/app/output`, () => ({ json: { lines: [], cursor: '', isCut: false } }));
    yak.answer('POST', `${address}/app`, () => ({ json: state }));
    yak.answer('POST', `${address}/app/case`, ({ body }) => {
        const row = state.cases.find(({ key }: Props) => key === body.key);
        state.copies[body.side] = {
            ...state.copies.head,
            shown: { setId: body.set, key: body.key, status: 'ready', run: `run-${body.side}-${body.key}`, error: null, page: row.page ?? '/', steps: [{ do: 'click', text: 'Settings' }], expect: ['Remind me'], ran: [{ command: row.setup, output: 'Made plant 1', ok: true }], answer: row.page === null ? { output: 'Sent 1 reminder', exitCode: 0 } : null },
        };

        return { json: state };
    });
    yak.answer('GET', `${address}/app/frame`, ({ query }) => ({ contentType: 'text/html', body: `<script>location.replace(${JSON.stringify(copyOrigin + query.path)})</script>` }));
    yak.answer('GET', new RegExp(`^${copyOrigin}/(?!yak-notes)`), { contentType: 'text/html', body: plantPage });
    yak.answer('GET', `${copyOrigin}/yak-notes.js`, { contentType: 'text/javascript', body: notesScript });
    yak.answer('GET', `${address}/questions`, () => ({ json: { questions: asked } }));
    yak.answer('POST', `${address}/questions`, ({ body }) => {
        const question = { id: 100 + asked.length, place: body.place, quote: body.quote, question: body.question, state: 'answered', activity: null, failure: null, isAccountProblem: false, retryAt: null, answer: 'From the schedule.', answerHtml: '<p>From the schedule.</p>', askedAt: '2026-03-02T09:00:00Z' };
        asked.push(question);

        return { status: 201, json: { question } };
    });
    yak.answer('PUT', new RegExp(`^${address}/comments/[^/]+$`), ({ path, body }) => {
        yak.props.draft.comments = [{ id: path.split('/').at(-1), place: body.place, startLine: null, body: body.body, quote: body.quote, state: 'kept', error: null }];

        return { json: yak.props.draft };
    });
}

/** The copy as the server keeps it. `change` edits the first answer; a test edits what this returns later. */
async function openReview(yak: Yak, change: (state: Props) => void = () => undefined, changeProps?: (props: Props) => void): Promise<Props> {
    const state: Props = {};
    answerForApp(yak, state);
    // The saved answer is known only once the page is chosen, so it goes in just before the page opens.
    await yak.open('review-page/app', changeProps, undefined, (saved) => {
        Object.assign(state, structuredClone(saved.answers![`${address}/app`]));
        change(state);
    });

    return state;
}

const failed = (code: string, reason: string | null = null) => (state: Props): void => {
    Object.assign(state.copies.head, { state: 'failed', code, reason });
    state.cases = [];
};
const nextPoll = (page: Page) => page.clock.runFor(2_500);

test('a repository that Yak does not work on has no App, records no video and asks for nothing', async ({ yak, page }) => {
    await yak.open('review-page/change', (props: Props) => {
        props.video = null;
    });

    await expect(page.locator('[data-review-file]').first()).toBeVisible();
    for (const key of ['app', 'video', 'files']) {
        await expect(tab(page, key)).toHaveCount(0);
    }
    await page.clock.runFor(60_000);
    expect(yak.sent.filter(({ path }) => path.startsWith(`${address}/app`) || path === `${address}/video`)).toEqual([]);
});

test('where previews are not set up the page opens on the files, and the App tab says why there is no app', async ({ yak, page }) => {
    await openReview(yak, (state) => {
        state.canRun = false;
        state.copies = { head: null, base: null };
        state.cases = [];
    }, (props) => {
        props.video = null;
    });

    await expect(page.getByTestId('review-file')).not.toHaveCount(0);
    await expect(page.getByTestId('review-tab-video')).toHaveCount(0);
    await page.getByTestId('review-tab-app').click();
    await expect(page.getByTestId('review-cannot-run')).toContainText('Yak cannot run the app');
});

test('a review opens on the app, and a case brings the person to its place', async ({ yak, page }) => {
    await openReview(yak);

    await expect(tab(page, 'app')).toHaveAttribute('aria-selected', 'true');
    await expect(frame(page).getByRole('heading', { name: 'Monstera' })).toBeVisible();
    expect(sentToApp(yak)).toHaveLength(1);

    await page.getByTestId('review-case').filter({ hasText: 'A plant that needs water' }).click();
    await expect(frame(page).getByText('Remind me')).toBeVisible();
    await expect(page.getByTestId('review-app-address')).toContainText('/plants/1');

    await page.getByRole('button', { name: 'Show what Yak ran' }).click();
    await expect(page.getByTestId('review-app')).toContainText('Made plant 1');

    await page.getByRole('button', { name: 'Before', exact: true }).click();
    expect((await yak.waitForSent('POST', `${address}/app/case`, 2)).body).toMatchObject({ key: 'case-1', side: 'base' });
    await expect(page.locator('iframe[title="The app before this change"]')).toBeVisible();

    await page.getByRole('button', { name: 'Why these cases?' }).click();
    await page.getByTestId('review-cases-why').getByRole('button', { name: 'Issue' }).click();
    await expect(page.getByTestId('review-about-tab-PLANT-12')).toHaveAttribute('aria-selected', 'true');
});

for (const [name, saved, place] of [['with running copies', 'review-page/app', 'app'], ['without running copies', 'review-page/change', 'code']] as const) {
    test(`from the list to a question, a comment from its answer, and back: ${name}`, async ({ yak, page }) => {
        const { answers } = savedPage(saved);
        answerForApp(yak, structuredClone(answers![`${address}/app`] ?? {}));
        await yak.open('reviews/list', (props: Props) => {
            props.reviewList.rows.find(({ number }: Props) => number === 41).href = address;
        }, undefined, (list) => {
            // The page fetches the files of the review from the answers of the page that opened first.
            list.answers = answers;
        });
        yak.serve(saved);

        await page.getByTestId('reviews-view').click();
        await page.getByTestId('review-view-all').click();
        await page.locator(`a[href="${address}"]`).click();
        await expect(page.getByTestId('review-page')).toBeVisible();

        if (place === 'app') {
            await frame(page).getByRole('button', { name: 'Settings' }).click();
            await expect(frame(page).getByText('Remind me')).toBeVisible();
            await page.getByTestId('review-app-ask').click();
            await frame(page).getByText('Water it tomorrow').click();
        } else {
            await expect(tab(page, 'app')).toHaveCount(0);
            await page.locator('[data-review-file="app/Services/WateringSchedule.php"] [data-testid="diff-line-new-17"]').click();
        }
        await page.getByLabel('Comment', { exact: true }).fill('Where does this day come from?');
        await page.getByTestId('review-comment-editor').getByRole('button', { name: 'Ask Yak', exact: true }).click();
        expect((await yak.waitForSent('POST', `${address}/questions`)).body.place).toMatch(new RegExp(`^${place}:`));

        const card = page.getByTestId('review-question').filter({ hasText: 'From the schedule.' }).first();
        await card.getByRole('button', { name: 'Add to review' }).click();
        await card.getByRole('button', { name: 'Add to review' }).click();
        expect((await yak.waitForSent('PUT', new RegExp('/comments/'))).body).toMatchObject({ body: 'From the schedule.', is_kept: place === 'app' });
        await expect(page.getByTestId('review-draft-comment').first()).toContainText('From the schedule.');

        await page.getByRole('link', { name: 'All reviews' }).click();
        await expect(page).toHaveURL(/\/reviews$/);
        await expect(page.getByTestId('reviews-view')).toContainText('All open');
        expect(sentToApp(yak)).toHaveLength(place === 'app' ? 1 : 0);
    });
}

test('the app keeps its place behind the other tabs', async ({ yak, page }) => {
    await openReview(yak);
    await frame(page).getByRole('button', { name: 'Settings' }).click();
    await frame(page).getByRole('checkbox').check();

    await tab(page, 'files').click();
    await expect(page.locator('[data-review-file]').first()).toBeVisible();
    await expect(page.getByTestId('review-app')).toBeHidden();
    await tab(page, 'video').click();
    await expect(page.getByTestId('review-video')).toBeVisible();

    await tab(page, 'app').click();
    await expect(frame(page).getByRole('checkbox')).toBeChecked();
});

test('the keys of the files do nothing while the app covers them', async ({ yak, page }) => {
    await openReview(yak);
    await expect(frame(page).getByRole('heading', { name: 'Monstera' })).toBeVisible();
    await page.keyboard.press('/');

    // An open list of files would cover the tabs.
    await tab(page, 'files').click();
    await expect(page.locator('[data-review-file]').first()).toBeVisible();
    await expect(page.getByRole('dialog')).toHaveCount(0);
});

test('a fold between parts with a gap opens from nothing, without a jump by the gap', async ({ yak, page }) => {
    await openReview(yak);
    const toggle = page.getByRole('button', { name: 'Why these cases?' });
    await expect(toggle).toBeVisible();
    await page.addStyleTag({ content: ':root { --motion-fold: 1000s !important; }' });
    const bar = page.getByTestId('review-cases');
    const shut = (await bar.boundingBox())!.height;

    await toggle.click();
    await expect.poll(() => page.getByTestId('review-cases-why').evaluate((element) => element.closest('.fold')!.getAnimations().length)).toBeGreaterThan(0);

    expect((await bar.boundingBox())!.height).toBeCloseTo(shut, 0);
});

test('a place in the app takes a question and a comment, which show below the app and under Questions', async ({ yak, page }) => {
    await openReview(yak);
    await expect(page.getByTestId('review-app-ask')).toBeEnabled();

    await page.getByTestId('review-app-ask').click();
    await frame(page).getByText('Water it tomorrow').click();
    await expect(page.getByTestId('review-spot')).toHaveCount(1);
    await page.getByLabel('Comment', { exact: true }).fill('Where does this day come from?');
    await page.getByTestId('review-comment-editor').getByRole('button', { name: 'Ask Yak', exact: true }).click();

    const { body } = await yak.waitForSent('POST', `${address}/questions`);
    expect(body).toMatchObject({ quote: 'Water it tomorrow', question: 'Where does this day come from?' });
    expect(body.place).toMatch(/^app:.+/);
    await expect(page.getByTestId('review-app-notes').getByTestId('review-question')).toContainText('From the schedule.');
    await expect(page.getByTestId('review-app-ask')).toBeFocused();

    await page.getByTestId('review-app-ask').click();
    await frame(page).getByRole('heading', { name: 'Monstera' }).click();
    await page.getByLabel('Comment', { exact: true }).fill('Show the nickname too.');
    await page.getByTestId('review-comment-editor').getByRole('button', { name: 'Add to review' }).click();
    expect((await yak.waitForSent('PUT', new RegExp('/comments/'))).body).toMatchObject({ quote: 'Monstera', is_kept: true });
    await expect(page.getByTestId('review-app-notes').getByTestId('review-draft-comment')).toContainText('Show the nickname too.');

    await page.getByTestId('review-app-notes').getByRole('button', { name: /Hide/ }).click();
    await tab(page, 'files').click();
    await page.getByTestId('review-about-tab-questions').click();
    await page.getByTestId('review-questions').getByRole('button', { name: 'App', exact: true }).click();
    await expect(tab(page, 'app')).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByTestId('review-app-notes').getByTestId('review-question')).toBeVisible();
});

test('the notes below the app open smoothly to the height they keep, and scroll when they are long', async ({ yak, page }) => {
    await openReview(yak, undefined, (props) => {
        props.draft.comments = Array.from({ length: 12 }, (_, index) => ({ id: `note-${index}`, place: `app:/plants/${index}`, startLine: null, body: `Show nickname ${index} too.`, quote: `Plant ${index}`, state: 'kept', error: null }));
    });
    const notes = page.getByTestId('review-app-notes');
    await expect(notes.getByRole('button', { name: /Show/ })).toBeVisible();
    await page.addStyleTag({ content: ':root { --motion-fold: 1000s !important; }' });
    await notes.getByRole('button', { name: /Show/ }).click();
    const panel = notes.locator('.fold');
    await expect.poll(() => panel.evaluate((element) => element.getAnimations().length)).toBeGreaterThan(0);
    const target = await panel.evaluate((element) => parseFloat(getComputedStyle(element).getPropertyValue('--collapsible-panel-height')));

    await panel.evaluate((element) => element.getAnimations().forEach((animation) => animation.finish()));

    await expect.poll(async () => (await panel.boundingBox())!.height).toBeCloseTo(target, 0);
    expect(target).toBeGreaterThan((await notes.boundingBox())!.height);
    await notes.getByText('Show nickname 11 too.').scrollIntoViewIfNeeded();
    await expect(notes.getByText('Show nickname 11 too.')).toBeInViewport();
});

test('the keyboard goes from the tabs to a case, and Escape leaves the pick and the editor', async ({ yak, page }) => {
    await openReview(yak);
    await tab(page, 'files').focus();
    await page.keyboard.press('Enter');
    await tab(page, 'app').focus();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('review-app')).toBeVisible();

    await page.getByTestId('review-case').first().focus();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('review-case').first()).toHaveAttribute('aria-pressed', 'true');
    await expect(frame(page).getByText('Remind me')).toBeVisible();

    const ask = page.getByTestId('review-app-ask');
    await ask.focus();
    await page.keyboard.press('Enter');
    await expect(ask).toHaveAttribute('aria-pressed', 'true');
    await page.keyboard.press('Escape');
    await expect(ask).toHaveAttribute('aria-pressed', 'false');

    await ask.click();
    await frame(page).getByText('Water it tomorrow').click();
    await expect(page.getByLabel('Comment', { exact: true })).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('review-spot')).toHaveCount(0);
    await expect(ask).toBeFocused();
});

test('a copy that starts shows its steps, waits when there is no room, and opens by itself', async ({ yak, page }) => {
    const state = await openReview(yak, (first) => Object.assign(first.copies.head, { state: 'waiting', code: 'waiting', sha: null }));
    await expect(page.getByTestId('review-copy-waiting')).toContainText('Every place for a running copy is taken');

    Object.assign(state.copies.head, { state: 'starting', code: null, step: 'probe', startedAt: 1772443800 });
    await nextPoll(page);
    await expect(page.getByTestId('review-copy-starting').locator('[aria-current="step"]')).toContainText('Wait for the app to answer');

    Object.assign(state.copies.head, { state: 'running', step: null, sha: 'c3f0a1b2c3d4e5f60718293a4b5c6d7e8f901234' });
    await nextPoll(page);
    await expect(frame(page).getByRole('heading', { name: 'Monstera' })).toBeVisible();
});

test('an app that did not start says why, and Yak can fix it', async ({ yak, page }) => {
    await openReview(yak, failed('start_failed', 'SQLSTATE[HY000]: no such table: plants'));
    await expect(tab(page, 'app')).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByTestId('review-copy-failed')).toContainText('no such table: plants');

    yak.answer('POST', `${address}/app/fix`, { status: 409, json: { message: 'Yak could not start a thread.' } });
    await page.getByRole('button', { name: 'Ask Yak to fix my copy' }).click();
    await expect(page.getByTestId('review-app').getByRole('alert')).toContainText('Yak could not start a thread.');
});

for (const [code, testId] of [['no_recipe', 'review-copy-no-recipe'], ['closed', 'review-copy-refused']]) {
    test(`a review without an app opens on its files (${code})`, async ({ yak, page }) => {
        await openReview(yak, failed(code, 'Yak runs only open pull requests.'));
        await expect(tab(page, 'files')).toHaveAttribute('aria-selected', 'true');
        await expect(page.locator('[data-review-file]').first()).toBeVisible();

        await tab(page, 'app').click();
        await expect(page.getByTestId(testId)).toBeVisible();
    });
}

test('a tab that the person picked stays when Yak finds out that there is no app', async ({ yak, page }) => {
    const state = await openReview(yak, (first) => Object.assign(first.copies.head, { state: 'starting', step: 'copy', sha: null }));
    await tab(page, 'video').click();
    failed('no_recipe')(state);
    await nextPoll(page);
    await expect(tab(page, 'video')).toHaveAttribute('aria-selected', 'true');
});

test('a server that does not answer leaves the rest of the review, and a second try opens the copy', async ({ yak, page }) => {
    let isDown = true;
    const state = await openReview(yak);
    yak.answer('POST', `${address}/app`, () => (isDown ? { status: 500, json: {} } : { json: state }));
    await page.reload();
    await expect(page.getByTestId('review-app-failed')).toBeVisible();
    await expect(page.getByTestId('review-about')).toBeVisible();

    isDown = false;
    await page.getByRole('button', { name: 'Try again' }).click();
    await expect(frame(page).getByRole('heading', { name: 'Monstera' })).toBeVisible();
});

test('Yak records a video for a pull request that has none, and it shows on the page', async ({ yak, page }) => {
    const state = await openReview(yak, undefined, (props) => {
        props.video = null;
    });
    yak.answer('POST', `${address}/video`, () => {
        state.video = { ...state.video, state: 'recording', step: 'film', startedAt: 1772443800 };

        return { json: state };
    });

    await tab(page, 'video').click();
    await page.getByRole('button', { name: 'Record a video' }).click();
    await expect(page.getByTestId('review-video-recording')).toContainText('Film the change');

    state.video = { ...state.video, state: 'failed', step: null, error: 'The branch did not start.' };
    await nextPoll(page);
    await expect(page.getByTestId('review-video-failed')).toContainText('The branch did not start.');
    await expect(page.getByRole('button', { name: 'Try again' })).toBeEnabled();

    state.video = { ...state.video, state: 'ready', error: null, url: '/walkthroughs/k72fw102/video' };
    await page.clock.runFor(21_000);
    await expect(page.getByLabel('Video of this pull request')).toBeVisible();
});

test('the row of links under the cases is there only when there is something to open', async ({ yak }) => {
    await openReview(yak);
    const { page } = yak;
    await expect(page.getByTestId('review-cases-links').getByRole('button', { name: 'Why these cases?' })).toBeVisible();
    await page.getByTestId('review-case').first().click();
    await expect(page.getByTestId('review-cases-links').getByRole('button', { name: 'Show what Yak ran' })).toBeVisible();


    await openReview(yak, (empty) => {
        empty.cases = [];
        empty.picking = { ...empty.picking, state: 'picking' };
    });
    await expect(page.getByTestId('review-cases-picking')).toBeVisible();
    await expect(page.getByTestId('review-cases-links')).toHaveCount(0);
});

test('screenshots without a walkthrough stay, and Yak can record the video above them', async ({ yak, page }) => {
    await openReview(yak, undefined, (props) => {
        props.video.url = null;
    });
    await tab(page, 'video').click();
    await expect(page.getByRole('button', { name: 'Record a video' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Open The page with the switch' })).toBeVisible();
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('a review opens on About, and a question about the app opens in a sheet', async ({ yak, page }) => {
        await openReview(yak);
        await expect(tab(page, 'about')).toHaveAttribute('aria-selected', 'true');
        await expect(page.getByTestId('review-app')).toHaveCount(0);
        expect(sentToApp(yak)).toHaveLength(1);

        await tab(page, 'app').tap();
        await page.getByTestId('review-app-ask').tap();
        await frame(page).getByText('Water it tomorrow').tap();
        await page.getByRole('dialog').getByRole('button', { name: 'Why is this needed?' }).tap();
        await expect(page.getByTestId('review-app-notes').getByTestId('review-question')).toContainText('From the schedule.');
        await expect(tab(page, 'app')).toHaveAttribute('aria-selected', 'true');
    });
});

/** Nothing of the panel is wider than its room, in every state and size. */
for (const [width, height] of [[1360, 860], [900, 800], [390, 844]]) {
    for (const colorScheme of ['light', 'dark'] as const) {
        test.describe(`at ${width} px, ${colorScheme}`, () => {
            test.use({ viewport: { width, height }, colorScheme });

            const states: Record<string, (state: Props) => void> = {
                running: () => undefined,
                starting: (state) => Object.assign(state.copies.head, { state: 'starting', step: 'start', startedAt: 1772443800 }),
                'no room': (state) => Object.assign(state.copies.head, { state: 'waiting', code: 'waiting' }),
                failed: failed('start_failed', `npm error ${'x'.repeat(200)}`),
                'no recipe': failed('no_recipe'),
            };

            for (const [name, change] of Object.entries(states)) {
                test(`the app fits: ${name}`, async ({ yak, page }) => {
                    await openReview(yak, change);
                    await tab(page, 'app').click();
                    const panel = page.getByTestId('review-app');
                    await expect(panel).toBeVisible();
                    const box = (await panel.boundingBox())!;
                    expect(box.x + box.width).toBeLessThanOrEqual(width);
                    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
                    if (process.env.REVIEW_SHOTS) {
                        await page.waitForLoadState('networkidle');
                        await page.screenshot({ path: `${process.env.REVIEW_SHOTS}/${width}-${colorScheme}-${name.replace(' ', '-')}.png` });
                    }
                });
            }
        });
    }
}

const startSteps = [['copy', 'Copy the sandbox'], ['docker', 'Start Docker'], ['branch', 'Get this branch'], ['build', 'Build this branch'], ['probe', 'Wait for the app to answer'], ['data', 'Set up the case']].map(([key, label]) => ({ key, label, seconds: key === 'docker' ? 12.4 : null }));

/** A copy in its build. Each request for output gets the lines after its cursor. */
async function openStart(yak: Yak, page: Page, copy: Props = {}, lines: string[] = ['$ make build', '#5 [2/9] RUN apk add']): Promise<{ state: Props; lines: string[]; cursors: string[] }> {
    const output = { lines, cursors: [] as string[] };
    const state = await openReview(yak, (server) => {
        yak.answer('GET', `${address}/app/output`, ({ query }) => {
            output.cursors.push(query.cursor ?? '');
            const from = Number(query.cursor || 0);

            return { json: { lines: output.lines.slice(from).map((text) => ({ text, isCommand: text.startsWith('$ ') })), cursor: String(output.lines.length), isCut: false } };
        });
        Object.assign(server.copies.head, { state: 'starting', sha: null, code: null, steps: startSteps, step: 'build', stepSince: Date.parse('2026-03-02T09:30:00Z') / 1000, startedAt: Date.parse('2026-03-02T09:30:00Z') / 1000, note: null, limitNote: null, reason: null }, copy);
        server.cases = [];
    });
    await expect(page.getByTestId('review-copy-output').or(page.getByTestId('review-copy-failed'))).toBeVisible();

    return Object.assign(output, { state });
}

test('a start shows its steps and its output from the first second, and asks only for new lines', async ({ yak, page }) => {
    const start = await openStart(yak, page);
    const output = page.getByTestId('review-copy-output');

    await expect(page.getByTestId('review-copy-starting')).toContainText('Your copy is starting');
    await expect(page.getByTestId('review-copy-starting').locator('[aria-current="step"]')).toContainText('Build this branch');
    await expect(page.getByTestId('review-copy-starting').getByRole('listitem').filter({ hasText: 'Start Docker' })).toContainText('12.4 s');
    await expect(output).toContainText('#5 [2/9] RUN apk add');

    start.lines.push('#6 [3/9] RUN composer install');
    await nextPoll(page);
    await expect(output).toContainText('#6 [3/9]');
    await expect(output.getByText('#5 [2/9]')).toHaveCount(1);
    expect(start.cursors).toContain('2');
});

test('output that a person scrolled up in stays there, until they go back to the end', async ({ yak, page }) => {
    const start = await openStart(yak, page, {}, Array.from({ length: 80 }, (_, index) => `line ${index}`));
    const output = page.getByTestId('review-copy-output');

    await output.evaluate((element) => element.scrollTo(0, 0));
    await expect(page.getByRole('button', { name: 'Go to the end' })).toBeVisible();
    start.lines.push('the newest line');
    await nextPoll(page);
    await expect(output).toContainText('the newest line');
    expect(await output.evaluate((element) => element.scrollTop)).toBe(0);
    await page.getByRole('button', { name: 'Go to the end' }).click();
    await expect.poll(() => output.evaluate((element) => element.scrollHeight - element.scrollTop - element.clientHeight)).toBeLessThan(24);
});

test('a long start says that a person can leave, and a failed one keeps its output', async ({ yak, page }) => {
    const start = await openStart(yak, page);

    await page.clock.fastForward('06:00');
    await expect(page.getByTestId('review-copy-starting')).toContainText('Your copy is still building');

    Object.assign(start.state.copies.head, { state: 'failed', code: 'too_slow', note: 'Yak waits 48 minutes for a start of this repository. “Build this branch” was still busy.' });
    await nextPoll(page);
    const failedCard = page.getByTestId('review-copy-failed');
    await expect(failedCard).toContainText('Yak stopped waiting');
    await expect(failedCard).toContainText('Build this branch, failed');
    await expect(failedCard.getByTestId('review-copy-output')).toContainText('#5 [2/9]');
    await expect(failedCard.getByRole('button', { name: 'Ask Yak to make it faster' })).toBeVisible();
});

test('a failure outside a command shows its cause below the output', async ({ yak, page }) => {
    const start = await openStart(yak, page);

    Object.assign(start.state.copies.head, { state: 'failed', code: 'start_failed', reason: 'No eth0 IPv4 for container deploy' });
    await nextPoll(page);
    const failedCard = page.getByTestId('review-copy-failed');

    await expect(failedCard.getByTestId('review-copy-output')).toContainText('#5 [2/9]');
    await expect(failedCard).toContainText('No eth0 IPv4');
});
