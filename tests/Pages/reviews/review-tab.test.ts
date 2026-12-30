import type { Page } from 'playwright/test';
import type { ThreadReviews } from '@/types/reviews';
import { flash } from '../settings/helpers.ts';
import { expect, savedPage, test } from '../support/yak.ts';

/* The words of each status are checked in reviewStatus.test.mjs, the groups and buttons in reviewTab.test.mjs, what the server sends in tests/Feature/Threads/Reviews. Here: what the screens show and what a press does. */

const ITEMS = '/threads/thread01/review-items';
const LOOP = '/threads/thread01/review-loop';
const SEND = '/threads/thread01/review-questions/1/send';
const DRAFT = '/threads/thread01/review-questions/1/draft';

const openTab = (page: Page) => page.getByTestId('thread-header-pr-review').click();
const itemOf = (props: { reviews: ThreadReviews }, key: string) => {
    const item = props.reviews.tabs?.[0].items.find((candidate) => candidate.key === key);

    if (item === undefined) {
        throw new Error(`The saved page has no item ${key}.`);
    }

    return item;
};

test.describe('one status in three places', () => {
    const states = [
        ['not-reviewed', 'Not checked yet', 'Check now'],
        ['reviewing', 'Yak is checking it', null, 'Checking'],
        ['fixing', 'Fixing 3 of 5', 'Answer'],
        ['questions', '3 questions for you', 'Answer'],
        ['stuck', '1 fix did not work', 'Open'],
        ['paused', 'Paused at the usage limit', 'Continue'],
        ['blocked', '2 to fix', 'Fix all 2'],
        ['approval', 'Assign a reviewer', 'Assign'],
    ] as const;

    for (const [state, title, action, chip = title] of states) {
        test(`the header, the bar and the tab say "${title}"`, async ({ yak, page }) => {
            await yak.open(`thread/reviews/state-${state}`);
            const bar = page.getByTestId('review-bar');

            await expect(page.getByTestId('thread-header-pr-review')).toHaveText(chip);
            await expect(bar.getByTestId('review-bar-title')).toHaveText(title);
            const isOnBar = action !== null;
            await expect(bar.getByRole('button').filter({ hasText: /\S/ })).toHaveCount(isOnBar ? 1 : 0);
            await expect(bar.locator('input, textarea, [role="radio"]')).toHaveCount(0);
            await openTab(page);
            await expect(page.getByTestId('review-status-title')).toHaveText(title);

            if (action === null) {
                await expect(page.getByTestId('review-status-action')).toHaveCount(0);
            } else {
                if (isOnBar) {
                    await expect(bar.getByTestId('review-bar-action')).toHaveText(action);
                }

                await expect(page.getByTestId('review-status-action')).toHaveText(action);
            }
        });
    }
});

test.describe('with a person in the sentence, the tab names them and the bar keeps its words', () => {
    for (const [state, onBar, inTab, action] of [
        ['new-commits', 'New commits to check', 'Priya did not look again yet', 'Change'],
        ['reviewed', 'Waiting for Priya to review', 'Priya did not look again yet', 'Change'],
        ['reply', "Check Yak's reply to Priya", 'A reply to Priya is ready', 'Read it'],
        ['ready', 'Ready to merge', 'Priya approved it', 'Merge'],
    ] as const) {
        test(inTab + ' beside ' + onBar, async ({ yak, page }) => {
            await yak.open(`thread/reviews/state-${state}`);
            await expect(page.getByTestId('review-bar-title')).toHaveText(onBar);
            await openTab(page);
            await expect(page.getByTestId('review-status-title')).toHaveText(inTab);
            await expect(page.getByTestId('review-status-action')).toHaveText(action);
        });
    }
});

test('a finding that two fixes did not solve is decided on the bar', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-your-call');
    const bar = page.getByTestId('review-bar');

    await expect(bar.getByTestId('review-bar-title')).toHaveText('1 fix needs your call');
    await expect(bar.getByTestId('review-bar-detail')).toHaveText('Everything else is fixed and checked');
    await expect(bar.getByTestId('review-bar-not-fixed')).toContainText('Fixed twice. The last fix also changes the stored name.');
    await expect(bar.getByTestId('review-bar-action')).toHaveCount(0);

    await yak.answer('POST', ITEMS, { status: 422, json: { message: 'Another request waits for this item.' } });
    await bar.getByRole('button', { name: "Don't fix" }).click();
    expect((await yak.waitForSent('POST', ITEMS)).body).toMatchObject({ action: 'dismiss' });
    await expect(bar.getByRole('alert')).toContainText('Another request waits for this item.');

    await bar.getByRole('button', { name: 'Try again' }).click();
    await expect.poll(() => yak.sentTo('POST', ITEMS).at(-1)?.body).toMatchObject({ action: 'retry' });
});

test('a finding leaves the bar as soon as a person decides about it', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-your-call');
    const list = page.getByTestId('review-bar').getByTestId('review-bar-not-fixed');
    let answer = (): void => undefined;
    const held = new Promise<void>((resolve) => { answer = resolve; });
    yak.answer('POST', ITEMS, async (sent) => {
        await held;
        itemOf(yak.props, String(sent.body.key)).state = 'wont_fix';
        flash(yak, { success: 'Yak will not fix it.' });
    });

    await list.getByRole('button', { name: "Don't fix" }).click();
    await expect(list).toHaveCount(0);

    answer();
    await expect(page.getByText('Yak will not fix it.')).toBeVisible();
    await expect(list).toHaveCount(0);
});

test('a person who can only read sees the finding without buttons', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-your-call', (props) => {
        props.canDrive = false;
    });
    const bar = page.getByTestId('review-bar');

    await expect(bar.getByTestId('review-bar-not-fixed')).toContainText('Fixed twice.');
    await expect(bar.getByRole('button', { name: 'Try again' })).toHaveCount(0);
    await expect(bar.getByRole('button', { name: "Don't fix" })).toHaveCount(0);
});

test('the bar names each finding that is not fixed and why, and the tab shows every try', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-tried');
    const bar = page.getByTestId('review-bar');

    await expect(bar).toContainText('2 not fixed after 8 rounds');
    await expect(bar.getByTestId('review-bar-detail')).toHaveCount(0);
    const rows = bar.getByTestId('review-bar-not-fixed').getByRole('listitem');
    await expect(rows).toHaveText([/The export breaks when a name holds a line break.*Fixed twice\. The last fix also changes the stored name\./, /No test covers an empty export.*Not tried yet\./]);

    await rows.first().getByRole('button').click();
    await expect(page.getByTestId('review-tries').getByRole('listitem')).toHaveText([/Put quotes around the name\. a41c9e2.*Check: A line break still starts a new row in the preview\./, /Removed line breaks before the export\. 7be03d5.*Check: The last fix also changes the stored name\./]);
    await expect(page.locator('[data-testid^="review-item-word-"]').filter({ hasText: '2 tries' })).toHaveCount(1);
});

test('the main thread leads to the sub-thread that asks', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-questions', ({ reviews }) => {
        for (const item of (reviews.tabs ?? [])[0].items) {
            if (item.question !== null) {
                item.question.threadId = 'thread02';
            }
        }
        reviews.address!.questions = null;
    });
    await openTab(page);
    await expect(page.getByTestId('review-detail-question')).toHaveText('Should the export include archived teams?');
    await expect(page.getByTestId('review-answer')).toHaveText('Answer');

    await page.getByTestId('review-bar').getByRole('button', { name: 'Answer' }).click();
    await yak.waitForSent('GET', '/threads/thread02');
});

test('questions lead, and the items Yak stopped at can go on beside them', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-questions', (props) => {
        const { reviews } = props;
        for (const { status } of [reviews.pullRequests[0], (reviews.tabs ?? [])[0]]) {
            Object.assign(status, { stop: { reason: 'rounds', count: 2, rounds: 3 }, counts: { ...status.counts, stuck: 2, toFix: 2, round: 12 } });
        }
        for (const key of ['finding:1', 'finding:2']) {
            itemOf(props, key).state = 'open';
        }
    });
    const bar = page.getByTestId('review-bar');

    await expect(bar.getByTestId('review-bar-title')).toHaveText('3 questions for you');
    await expect(bar.getByTestId('review-bar-detail')).toHaveText('Should the export include archived teams?');
    await expect(bar.getByTestId('review-bar-not-fixed').getByRole('listitem')).toHaveCount(2);
    await expect(bar.getByRole('button', { name: 'Keep fixing' })).toHaveCount(1);
    await bar.getByRole('button', { name: 'Answer' }).click();

    const groups = page.locator('[data-testid^="review-group-"]');
    await expect(groups.nth(0)).toContainText('Questions');
    await expect(groups.nth(0)).toContainText('Should the export include archived teams?');
    await expect(groups.nth(1)).toContainText('Not fixed');
    await expect(page.getByTestId('review-item-word-finding:1')).toHaveText('1 try');

    await page.getByTestId('review-status-keep-fixing').click();
    expect((await yak.waitForSent('POST', LOOP)).body).toMatchObject({ action: 'fix_all' });
});

test.describe('the items', () => {
    test('a thread that does not own the pull request shows them without buttons', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-blocked', ({ reviews }) => {
            reviews.pullRequests[0].isPrimary = false;
            reviews.pullRequests[0].status.reason = 'In another thread';
            (reviews.tabs ?? [])[0].status.reason = 'In another thread';
        });
        await openTab(page);

        await expect(page.getByTestId('review-status-detail')).toHaveText('In another thread');
        await expect(page.getByTestId('review-detail-finding:1')).toBeVisible();
        await expect(page.getByTestId('review-detail-footer').getByRole('button')).toHaveCount(0);
        await expect(page.getByTestId('review-status-action')).toHaveCount(0);
    });

    test('Fix it shows Queued with Undo before the server answers, and the undo goes out after it', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-blocked');
        await openTab(page);
        let answer = (): void => undefined;
        const held = new Promise<void>((resolve) => { answer = resolve; });
        yak.answer('POST', ITEMS, async (sent) => {
            if (sent.body.action === 'fix') {
                await held;
            }
            itemOf(yak.props, 'finding:1').request = sent.body.action === 'fix' ? { kind: 'fix', option: null, byName: 'Jane Cooper', canUndo: true } : null;
        });

        await page.getByTestId('review-fix-it').click();
        await expect(page.getByTestId('review-detail-state')).toHaveText('Queued');
        await expect(page.getByTestId('review-item-word-finding:1')).toHaveText('Queued');
        expect((await yak.waitForSent('POST', ITEMS)).body).toEqual({ repo: 'acme/app', number: 214, key: 'finding:1', action: 'fix' });

        await page.getByTestId('review-undo').click();
        await expect(page.getByTestId('review-detail-state')).toHaveText('Not fixed');
        expect(yak.sentTo('POST', ITEMS)).toHaveLength(1);

        answer();
        expect((await yak.waitForSent('POST', ITEMS, 2)).body.action).toBe('undo');
        await expect(page.getByTestId('review-fix-it')).toBeVisible();
    });

    test('a refused press shows its reason and goes back', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-blocked');
        await openTab(page);
        yak.answer('POST', ITEMS, () => {
            yak.props.flash = { ...yak.props.flash, error: 'Yak is already working on this item.' };
        });

        await page.getByTestId('review-fix-it').click();

        await expect(page.getByTestId('review-action-failed')).toContainText('Yak is already working on this item.');
        await expect(page.getByTestId('review-detail-state')).toHaveText('Not fixed');
        await expect(page.getByTestId('review-fix-it')).toBeVisible();
    });

    test('a fix that failed can run again, and one that landed can be reverted', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-stuck');
        await openTab(page);

        await expect(page.getByTestId('review-tries')).toContainText('The test for failed exports still fails after 3 tries.');
        await page.getByTestId('review-try-again').click();
        expect((await yak.waitForSent('POST', ITEMS)).body).toMatchObject({ key: 'finding:3', action: 'retry' });

        await page.getByTestId('review-item-finding:1').click();
        await expect(page.getByTestId('review-detail-state')).toHaveText('Fixed and checked b72d4f1');
        await page.getByTestId('review-revert').click();
        expect((await yak.waitForSent('POST', ITEMS, 2)).body).toMatchObject({ key: 'finding:1', action: 'revert' });
    });

    test("an item shows the reviewer's whole comment under its sentence", async ({ yak, page }) => {
        await yak.open('thread/reviews/state-reviewed');
        yak.answers['/threads/thread01/reviews/214/findings'].findings[0].restHtml = '<p>A 50 MB file goes through CommonMark on every view.</p>';
        await openTab(page);
        await page.getByTestId('feedback-yak-done').click();
        await page.getByTestId('review-item-finding:1').click();

        await expect(page.getByTestId('review-detail-body')).toHaveText('A 50 MB file goes through CommonMark on every view.');
    });

    test("an item Yak won't fix can still be fixed on request", async ({ yak, page }) => {
        await yak.open('thread/reviews/state-reviewed', (props) => {
            Object.assign(itemOf(props, 'finding:1'), { state: 'wont_fix', sha: null });
        });
        await openTab(page);
        await page.getByTestId('feedback-yak-done').click();
        await page.getByTestId('review-item-finding:1').click();
        await page.getByTestId('review-fix-it').click();
        expect((await yak.waitForSent('POST', ITEMS)).body).toMatchObject({ key: 'finding:1', action: 'fix' });
    });

    test('a choice Yak made shows why, and switches with one press', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-reviewed');
        await openTab(page);
        const choice = page.getByTestId('review-choice');
        await expect(page.getByTestId('feedback-yak-done')).toContainText('1 choice of Yak');
        await page.getByTestId('feedback-yak-done').click();
        await page.getByTestId('review-item-finding:4').click();

        await expect(choice).toContainText('Yak chose this · Spreadsheets and scripts both read it');
        await choice.getByRole('radio', { name: 'The date as the page shows it' }).click();
        await page.getByTestId('review-use-option').click();

        expect((await yak.waitForSent('POST', ITEMS)).body).toMatchObject({ key: 'finding:4', action: 'option', option: 'The date as the page shows it' });
    });

    test('j and k move through the list', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-stuck');
        await openTab(page);

        await page.locator('body').press('j');
        await expect(page.getByTestId('review-item-finding:4')).toHaveAttribute('aria-current', 'true');
        await page.locator('body').press('k');
        await expect(page.getByTestId('review-item-finding:3')).toHaveAttribute('aria-current', 'true');
    });

    test('j and k leave the list alone while the conversation with Yak covers it', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-stuck');
        await openTab(page);
        await expect(page.getByTestId('review-item-finding:3')).toHaveAttribute('aria-current', 'true');

        await page.keyboard.press('Control+j');
        await page.getByTestId('ask-back').press('j');
        await expect(page.getByTestId('review-item-finding:3')).toHaveAttribute('aria-current', 'true');
        await page.keyboard.press('Escape');
        await expect(page.locator('.ask-page')).not.toHaveAttribute('inert', '');
        await page.locator('body').press('j');
        await expect(page.getByTestId('review-item-finding:4')).toHaveAttribute('aria-current', 'true');
    });
});

test.describe('the whole review', () => {
    test('new commits name the next review and can be reviewed now; a refusal stands in the bar', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-new-commits');
        await expect(page.getByTestId('review-bar-detail')).toHaveText('Waiting for the thread to settle · Yak checks at 9:40 AM');
        const why = page.getByTestId('review-bar').getByRole('button', { name: 'Why wait?' });
        const tip = page.getByTestId('review-wait-tip');
        await why.hover();
        await expect(tip).toContainText('quiet for 10 minutes');
        await page.mouse.move(0, 0);
        await expect(tip).toBeHidden();
        await why.click();
        await expect(tip).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(tip).toBeHidden();
        await page.keyboard.press('Tab');
        await page.keyboard.press('Shift+Tab');
        await expect(why).toBeFocused();
        await expect(tip).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(tip).toBeHidden();
        await openTab(page);
        await expect(page.getByTestId('review-view-changes')).toBeVisible();
        yak.answer('POST', LOOP, () => {
            yak.props.flash = { ...yak.props.flash, error: 'Yak is fixing. The next review starts when it is done.' };
        });

        await page.getByTestId('review-bar-action').click();

        expect((await yak.waitForSent('POST', LOOP)).body).toEqual({ repo: 'acme/app', number: 214, action: 'review' });
        await expect(page.getByTestId('review-bar-refusal')).toHaveText('Yak is fixing. The next review starts when it is done.');
    });

    test('Continue stays locked until the usage limit resets', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-paused');
        await expect(page.getByTestId('review-bar-detail')).toHaveText('2 of 5 fixed · resets at 11:30 AM');
        await expect(page.getByTestId('review-bar-action')).toBeDisabled();

        await page.clock.fastForward('02:05:00');
        await page.getByTestId('review-bar-action').click();
        expect((await yak.waitForSent('POST', LOOP)).body.action).toBe('continue');
    });

    test('Merge opens the merge menu of the pull request', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-ready');
        await openTab(page);
        await page.getByTestId('review-status-action').click();
        await expect(page.getByTestId('pull-request-popup')).toBeVisible();
    });

    test('Merge opens the list of the header while other work has no pull request yet', async ({ yak, page }) => {
        const { board } = savedPage('thread/families/pull-requests').props;
        await yak.open('thread/reviews/state-ready', (props) => {
            props.board = { ...board!, rows: [{ ...board!.rows[1], pullRequest: null }] };
        });
        await page.getByTestId('thread-dock-toggle-review').click();
        await page.getByTestId('review-status-action').click();
        await expect(page.getByTestId('thread-header-pull-requests-popup')).toBeVisible();
    });

    test('Merge opens the menu over the review bar in a closed thread, whose header has no merge menu', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-ready', (props) => {
            props.thread.status = 'closed';
        });
        await openTab(page);
        await page.getByTestId('review-status-action').click();
        await expect(page.getByTestId('bar-merge-menu')).toBeVisible();
    });

    test('a merged pull request has no bar', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-ready', (props) => {
            for (const part of [props.reviews.pullRequests[0], props.reviews.tabs?.[0]]) {
                if (part !== undefined) {
                    part.status = { ...part.status, key: 'merged', tone: 'idle' };
                }
            }
            props.reviews.pullRequests[0].pullRequest.state = 'merged';
        });
        await expect(page.getByTestId('review-line-214')).toContainText('Merged');
        await expect(page.getByTestId('review-bar')).toHaveCount(0);
    });

    test('a held deep review starts now on request', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-reviewed', (props) => {
            props.reviews.pullRequests[0].canResumeDeep = true;
            for (const part of [props.reviews.pullRequests[0], props.reviews.tabs?.[0]]) {
                if (part !== undefined) {
                    part.status = { ...part.status, key: 'deep_waiting', tone: 'work' };
                }
            }
        });
        await openTab(page);
        await page.getByTestId('review-resume-deep').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/reviews/214/resume-deep')).body.repo).toBe('acme/app');
    });
});

test.describe('the questions', () => {
    const answerSent = (props: { reviews: ThreadReviews }, ids: string[]) => {
        for (const step of props.reviews.address?.questions?.steps ?? []) {
            if (ids.includes(step.id)) {
                Object.assign(step, { isSent: true, answer: { choices: [step.options[0].label], other: null, byName: 'Jane Cooper', at: '2026-03-02T09:31:00+00:00' } });
            }
        }
    };

    test('Answer in the bar opens the question with its pictures; Send locks it and moves to the next open one', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-questions');
        yak.answer('POST', SEND, (sent) => answerSent(yak.props, sent.body.steps));
        await page.getByTestId('review-bar-action').click();
        const first = page.getByTestId('review-question-s1');

        await expect(first.getByTestId('review-question-label')).toContainText('Should the export include archived teams?');
        await expect(first.getByRole('img', { name: 'Where the totals differ' })).toBeVisible();
        await expect(first).toContainText('Recommended');
        await expect(first).not.toContainText('Write your own answer');
        await expect(page.getByTestId('review-send-answer')).toBeDisabled();

        await first.getByRole('radio', { name: 'Include them' }).click();
        expect((await yak.waitForSent('PUT', DRAFT)).body).toEqual({ step: 's1', choices: ['Include them'], other: null });
        await page.getByTestId('review-send-answer').click();

        expect((await yak.waitForSent('POST', SEND)).body.steps).toEqual(['s1']);
        await expect(page.getByTestId('review-question-s2')).toHaveAttribute('data-sent', 'false');

        await page.getByTestId('review-question-step-s1').click();
        await expect(first).toHaveAttribute('data-sent', 'true');
        await expect(page.getByTestId('review-question-sent')).toHaveText('Sent by Jane Cooper');
        await expect(first.getByRole('radio', { name: 'Leave them out' })).toBeDisabled();
    });

    test('a picked answer is still there after a sub-thread asked a question and another item was open', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-questions');
        yak.answer('PUT', DRAFT, { status: 500, body: 'Server error' });
        await page.getByTestId('review-bar-action').click();
        const answer = page.getByTestId('review-question-s1').getByRole('radio', { name: 'Leave them out' });
        await answer.click();
        await yak.waitForSent('PUT', DRAFT);

        yak.props.openQuestions = [{ id: 'q1', kind: 'sub_thread', threadId: 'child001', from: 'scout', forName: null, questions: [{ text: 'Which size should the test use?', options: ['310 MB', '1 GB'] }], canAnswer: true }];
        yak.append('thread', { status: 'open', sandboxState: 'none', runnerState: 'idle', blockedReason: null, showKey: 'question-asked' });
        await expect(page.getByTestId('open-question')).toBeVisible();

        await page.getByTestId('review-item-finding:1').click();
        await expect(answer).toHaveCount(0);
        await page.getByTestId('review-bar-action').click();
        await expect(answer).toHaveAttribute('aria-checked', 'true');
    });

    test('an answer that could not be sent is kept, and all recommendations go out together', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-questions');
        await page.getByTestId('review-bar-action').click();
        yak.answer('POST', SEND, { status: 500, body: 'Server error' });

        await page.getByTestId('review-question-s1').getByRole('radio', { name: 'Leave them out' }).click();
        await page.getByTestId('review-send-answer').click();
        await expect(page.getByTestId('review-question-error')).toContainText('Your answer is kept.');
        await expect(page.getByTestId('review-question-s1').getByRole('radio', { name: 'Leave them out' })).toHaveAttribute('aria-checked', 'true');

        await page.getByTestId('review-use-recommendations').click();
        expect((await yak.waitForSent('POST', SEND, 2)).body.steps).toEqual(['s1', 's2', 's3']);
    });

    test.describe('on a phone', () => {
        test.use({ viewport: { width: 400, height: 860 }, isMobile: true, hasTouch: true });

        test('Answer brings the question to the top and Send stays in view', async ({ yak, page }) => {
            await yak.open('thread/reviews/state-questions');
            await page.getByTestId('thread-phone-tab-review').click();
            await page.getByTestId('review-status-action').click();

            await expect(page.getByTestId('review-question-label')).toBeInViewport({ ratio: 1 });
            await expect(page.getByTestId('review-send-answer')).toBeInViewport({ ratio: 1 });
            await page.getByTestId('review-question-s1').getByRole('radio', { name: 'Leave them out' }).scrollIntoViewIfNeeded();
            await expect(page.getByTestId('review-send-answer')).toBeInViewport({ ratio: 1 });
            await page.getByTestId('review-item-finding:1').click();
            await expect(page.getByTestId('review-detail-sentence')).toBeInViewport();
            expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(400);
        });
    });
});

test('a fix turn of Yak reads as a round, with what it did once it is done', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-fixing');
    const turn = page.getByTestId('review-turn');

    await expect(turn.getByTestId('review-turn-round')).toHaveText('Round 1');
    await expect(turn).toContainText('6 items, 1 from Priya');
    await expect(turn).toContainText('Fixing 3 of 6');
    await expect(page.getByText('Fix the review feedback on #214')).toHaveCount(0);

    yak.props.reviews.address!.plan!.isRunning = false;
    for (const item of yak.props.reviews.address!.plan!.items) {
        item.status = item.status === 'fixed' ? 'fixed' : 'handled';
    }
    yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'turn-done' });

    await expect(turn.getByTestId('review-turn-result')).toHaveText('2 fixed, 4 already fixed');
    await expect(turn).not.toContainText('Fixing');
});

test('a reply to a teammate opens from the bar, and the code can change instead', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-reply');
    await page.getByTestId('review-bar-action').click();

    await expect(page.getByTestId('feedback-person-priya-shah').getByLabel('Yak wrote an answer. Change it, or send it as you.')).toHaveValue(/keeps its own header/);
    await page.getByRole('button', { name: 'Change the code instead' }).click();
    expect((await yak.waitForSent('POST', ITEMS)).body).toMatchObject({ action: 'fix' });
});
