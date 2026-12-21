import type { Page } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';

/* The words and the choice of button are checked in reviewStatus.test.mjs and reviewTab.test.mjs. Here: the people picker from the first press to GitHub's answer. */

const PANEL = '/threads/thread01/pull-requests';
const ASK = /^\/threads\/thread01\/pull-requests\/\d+\/request-review$/;
const person = (page: Page, name: string) => page.getByTestId('review-bar-action-people').getByRole('checkbox', { name: new RegExp(name) });
const run = (status: string, result: unknown = null, message: string | null = null) => ({ id: 900, kind: 'request-review', status, message, result, url: null, resolvedAt: null });

/** GitHub's answer arrives with the next read of the pull requests. */
function answers(yak: Yak, outcome: ReturnType<typeof run>): void {
    yak.answer('POST', ASK, () => {
        const row = yak.answers[PANEL].pullRequests[0];
        row.actionRuns = { ...row.actionRuns, 'request-review': outcome };

        return { status: 202, json: run('pending') };
    });
}

test('the picker assigns a person and closes when GitHub has them', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-approval');
    answers(yak, run('succeeded', { outcome: 'done' }));
    await expect(page.getByTestId('review-bar-detail')).toHaveText('GitHub needs 1 approval');
    await page.getByTestId('review-bar-action').click();
    const send = page.getByTestId('review-bar-action-send');

    await expect(send).toBeDisabled();
    await person(page, 'Sam').check();
    await send.click();

    expect((await yak.waitForSent('POST', ASK)).body).toEqual({ reviewers: ['sam-lee'] });
    await page.clock.runFor(1_000);
    await expect(page.getByTestId('review-bar-action-people')).toHaveCount(0);
});

test("GitHub's refusal shows in the picker, with the choice kept", async ({ yak, page }) => {
    await yak.open('thread/reviews/state-approval');
    answers(yak, run('succeeded', { outcome: 'refused', reason: 'Reviews may only be requested from collaborators.' }));
    await page.getByTestId('review-bar-action').click();
    await person(page, 'Sam').check();
    await page.getByTestId('review-bar-action-send').click();
    await yak.waitForSent('POST', ASK);
    await page.clock.runFor(1_000);

    await expect(page.getByTestId('review-bar-action-problem')).toContainText('only be requested from collaborators');
    await expect(person(page, 'Sam')).toBeChecked();
    await expect(page.getByTestId('review-bar-action-send')).toBeEnabled();
});

test('the picker waits for the people, and offers a retry when they do not come', async ({ yak, page }) => {
    let release = (): void => undefined;
    const held = new Promise<void>((resolve) => { release = resolve; });
    let isBroken = true;
    yak.answer('GET', PANEL, async () => {
        await held;

        return isBroken ? { status: 403, json: { message: 'No' } } : undefined;
    });
    await yak.open('thread/reviews/state-approval');
    await page.getByTestId('review-bar-action').click();
    await expect(page.getByTestId('review-bar-action-loading')).toBeVisible();

    release();
    await expect(page.getByTestId('review-bar-action-load-error')).toBeVisible();
    isBroken = false;
    await page.getByTestId('review-bar-action-retry').click();
    await expect(person(page, 'Sam')).toBeVisible();
});

test('a person who was asked can be swapped for another', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-approval', ({ reviews }) => {
        for (const holder of [reviews.pullRequests[0], (reviews.tabs ?? [])[0]]) {
            holder.status.blockers = [{ kind: 'teammate', name: 'Priya' }];
            holder.status.tone = 'idle';
            holder.status.people = { ...holder.status.people, isAsked: true };
        }
    });
    yak.answers[PANEL].pullRequests[0].approval.requestedReviewers = ['priya-shah'];
    await page.getByTestId('review-bar-action').click();

    await expect(person(page, 'Priya')).toBeChecked();
    await person(page, 'Priya').uncheck();
    await person(page, 'Sam').check();
    await expect(page.getByTestId('review-bar-action-send')).toHaveText('Save');
    await page.getByTestId('review-bar-action-send').click();

    expect((await yak.waitForSent('POST', ASK)).body).toEqual({ reviewers: ['sam-lee'], removed: ['priya-shah'] });
});

test('the keyboard opens the picker, picks, and Escape gives the focus back', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-approval');
    const button = page.getByTestId('review-bar-action');
    await button.focus();
    await page.keyboard.press('Enter');
    await person(page, 'Sam').focus();
    await page.keyboard.press('Space');
    await expect(person(page, 'Sam')).toBeChecked();

    await page.keyboard.press('Escape');
    await expect(page.getByTestId('review-bar-action-people')).toHaveCount(0);
    await expect(button).toBeFocused();
});

test('an optional review is offered beside Merge, which stays on the card', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-ready', ({ reviews }) => {
        for (const holder of [reviews.pullRequests[0], (reviews.tabs ?? [])[0]]) {
            holder.status.people = { ...holder.status.people, approvedBy: [], canAssign: true };
        }
    });

    await expect(page.getByTestId('review-card-merge')).toBeVisible();
    await expect(page.getByTestId('review-bar-title')).toHaveText('No reviewer assigned');
    await expect(page.getByTestId('review-bar').getByRole('button')).toHaveText(['Assign reviewer']);
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('the picker fits and its rows are large enough to touch', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-approval');
        await page.getByTestId('review-bar-action').click();
        const row = person(page, 'Sam').locator('xpath=ancestor::label');

        await expect.poll(async () => (await row.boundingBox())?.height).toBeGreaterThanOrEqual(44);
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(375);
    });
});
