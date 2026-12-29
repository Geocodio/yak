import type { Page } from 'playwright/test';
import { runInApp } from '../embed/helpers.ts';
import { expect, test } from '../support/yak.ts';

const row = (page: Page, thread: string) => page.getByTestId(`board-row-${thread}`);
const [api, website, docs] = ['ape00001', 'web00001', 'dcs00001'];

test('shows every part with its state, and a click shows the brief, the steps and what came back', async ({ yak, page }) => {
    await yak.open('thread/families/board');

    await expect(page.getByTestId('board-title')).toContainText('1 of 3 ready');
    await expect(row(page, api)).toContainText('3 files, checks passed');
    await expect(row(page, api).getByTestId('board-pull-request')).toHaveAttribute('href', 'https://github.com/acme/app/pull/12');
    await expect(row(page, website).getByTestId('board-row-steps')).toContainText('Plan · 1 of 3 done');
    await expect(row(page, website).getByTestId('board-row-line')).toContainText('Running the tests');
    await expect(page.getByTestId('board-joint-test')).toContainText('Waiting');

    // A part that failed is open already and offers the ways out.
    await expect(row(page, docs).getByTestId('board-row-content')).toContainText('The link checker found 3 broken links.');
    await expect(row(page, docs).getByTestId('board-try-again')).toBeVisible();
    await row(page, docs).getByTestId('board-row-more').click();
    await expect(page.getByTestId('board-leave-out')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('board-leave-out')).toBeHidden();

    await expect(row(page, api).getByTestId('board-row-content')).toBeHidden();
    await row(page, api).getByTestId('board-row-toggle').click();
    await expect(row(page, api).getByTestId('board-row-toggle')).toHaveAttribute('aria-expanded', 'true');
    await expect(row(page, api).getByTestId('board-row-content')).toContainText('Brief sent');
    await expect(row(page, api).getByTestId('board-row-content')).toContainText('Do the api work.');
    await expect(row(page, api).getByTestId('board-row-content')).toContainText('Reported back after 12m');

    await row(page, website).getByTestId('board-row-toggle').click();
    await expect(row(page, website).getByTestId('step-list')).toContainText('Open the pull request');
    await expect(row(page, website).getByTestId('board-stop')).toBeVisible();

    await row(page, api).getByTestId('board-row-more').click();
    await page.getByTestId('board-open-page').click();
    await yak.waitForSent('GET', '/threads/ape00001');
});

test('draws the line through the middle of every state icon, also after a row opens', async ({ yak, page }) => {
    await yak.open('thread/families/board');
    await expect(page.getByTestId('board-wires')).toBeVisible();

    // The end of each branch against the centre of the icon it belongs to, in the space of the card.
    const largestMiss = () => page.evaluate(() => {
        const card = document.querySelector('[data-testid="thread-board"]') as HTMLElement;
        const top = card.getBoundingClientRect().top + card.clientTop;
        const paths = [...document.querySelectorAll<SVGPathElement>('[data-testid="board-wires"] path')].slice(1);

        return paths.length !== 3 ? 99 : Math.max(...[...document.querySelectorAll('[data-board-node]')].map((node, index) => {
            const box = node.getBoundingClientRect();

            return Math.abs(box.top + box.height / 2 - top - paths[index].getPointAtLength(paths[index].getTotalLength()).y);
        }));
    });

    await expect.poll(largestMiss).toBeLessThanOrEqual(1);
    await row(page, api).getByTestId('board-row-toggle').click();
    await expect(row(page, api).getByTestId('board-row-content')).toBeVisible();
    await expect.poll(largestMiss).toBeLessThanOrEqual(1);
    await expect(page.getByTestId('board-dot')).toHaveCount(0);
});

test('shows the times as lanes, opens the part of a bar, and says the same in a table', async ({ yak, page }) => {
    await yak.open('thread/families/board');
    await page.getByTestId('board-timeline-toggle').click();

    await expect(page.locator('[data-testid="board-timeline-bar"][data-kind="working"][aria-label^="Api: working for 12 min"]')).toBeVisible();
    const everyBarIsInItsLane = await page.getByTestId('board-timeline-bar').evaluateAll((bars) => bars.every((bar) => {
        const lane = bar.parentElement!.getBoundingClientRect();
        const box = bar.getBoundingClientRect();

        return box.left >= lane.left - 0.5 && box.right <= lane.right + 0.5;
    }));
    expect(everyBarIsInItsLane).toBe(true);

    await page.locator('[data-testid="board-timeline-bar"][data-kind="working"][aria-label^="Api:"]').click();
    await expect(row(page, api).getByTestId('board-row-content')).toBeVisible();
    await page.getByTestId('board-timeline-table-toggle').click();
    await expect(page.getByTestId('board-timeline-table')).toContainText('12 min');
    await expect(page.getByTestId('board-timeline-table')).toContainText('Still going');
});

test('follows the keys and commands of the page', async ({ yak, page }) => {
    await yak.open('thread/families/board');
    await expect(page.getByTestId('thread-board')).toBeVisible();
    const send = (command: string) => page.evaluate((name) => window.dispatchEvent(new CustomEvent('yak:board-command', { detail: { command: name } })), command);
    const focused = () => page.evaluate(() => [...document.querySelectorAll('[data-board-row-button]')].indexOf(document.activeElement as Element));

    await send('next');
    await expect.poll(focused).toBe(0);
    await send('next');
    await expect.poll(focused).toBe(1);
    await send('previous');
    await expect.poll(focused).toBe(0);
    await page.keyboard.press('Enter');
    await expect(page.locator(':focus')).toHaveAttribute('aria-expanded', 'true');
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('shows the number of the pull request, and keeps an open row and the times inside the screen', async ({ yak, page }) => {
        await yak.open('thread/families/board');
        const fits = () => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth);

        await expect(row(page, api)).toContainText('#12');
        await expect(page.getByTestId('board-open-all')).toHaveCount(0);
        await row(page, api).getByTestId('board-row-toggle').click();
        await expect(row(page, api).getByTestId('board-row-content')).toBeVisible();
        await page.getByTestId('board-timeline-toggle').click();
        await expect(page.getByTestId('board-timeline-chart')).toBeVisible();
        await expect.poll(() => fits()).toBe(true);
    });
});

test('ticks an item of the checklist, and names the person who checked it once the server says so', async ({ yak, page }) => {
    await yak.open('thread/families/board');
    await expect(page.getByTestId('checklist-card')).toContainText('Before you merge');

    yak.answer('PATCH', '/threads/thread01/checklist/1', () => {
        yak.props.checklist[0].isDone = true;
    });
    await page.getByTestId('checklist-item-1').getByRole('checkbox').click();
    const sent = await yak.waitForSent('PATCH', '/threads/thread01/checklist/1');
    expect(sent.body).toMatchObject({ done: true });
    await expect(page.locator('[data-testid="checklist-item-1"][data-done]')).toBeVisible();
    await expect(page.getByTestId('checklist-done-by')).toHaveCount(0);

    // Only once the work is shared does the page name who checked the item.
    yak.props.checklist[0].isDone = true;
    yak.props.checklist[0].doneBy = 'Jane Cooper';
    yak.props.thread.sharedWorkStartedAt = '2026-03-02T09:00:00+00:00';
    await page.reload();
    await expect(page.getByTestId('checklist-item-1')).toContainText('Checked by Jane');
    await expect(page.getByTestId('checklist-item-2').getByTestId('checklist-done-by')).toHaveCount(0);
});

test.describe('inside the app', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('fits the phone with a row and the times open, and leaves out the button that opens every row', async ({ yak, page }) => {
        await runInApp(page);
        // Two open pull requests: the footer that opens every one of them in GitHub is a thing of the web page.
        await yak.open('thread/families/embed-board', (props) => {
            props.board!.rows[1].pullRequest = { ...props.board!.rows[0].pullRequest!, number: 13, url: 'https://github.com/acme/app/pull/13' };
        });
        const fits = () => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth);

        await expect.poll(() => fits()).toBe(true);
        await expect(page.getByTestId('thread-header')).toHaveCount(0);
        await expect(row(page, api)).toContainText('#12');
        await expect(page.getByTestId('board-open-all')).toHaveCount(0);
        await row(page, api).getByTestId('board-row-toggle').click();
        await expect(row(page, api).getByTestId('board-row-content')).toBeVisible();
        await page.getByTestId('board-timeline-toggle').click();
        await expect(page.getByTestId('board-timeline-chart')).toBeVisible();
        await expect.poll(() => fits()).toBe(true);
    });
});

test('names the files that go along with a brief, and says when they can end up in public', async ({ yak, page }) => {
    await yak.open('thread/families/board', (props) => {
        for (const part of props.board!.rows) {
            Object.assign(part, part.threadId === api ? { files: ['mockup.html', 'images.zip'], repoIsPublic: true } : {});
        }
    });
    await row(page, api).getByTestId('board-row-toggle').click();
    await expect(row(page, api).getByTestId('board-row-files')).toHaveText('mockup.html, images.zip. This repository is public, so they can end up in public.');
    await row(page, website).getByTestId('board-row-toggle').click();
    await expect(row(page, website).getByTestId('board-row-files')).toHaveCount(0);
});

test('the arrow keys wait in the effort of a planned part while it saves', async ({ yak, page }) => {
    await yak.open('thread/families/pull-requests', (props) => {
        const [row] = props.board!.rows;
        props.board!.rows = [{ ...row, key: 'later', threadId: null, name: 'Later part', state: 'planned', stateText: 'Planned', pullRequest: null, model: 'opus', effort: 'low', actions: { ...row.actions, canEdit: true } }];
    });
    const url = '/threads/thread01/plan/parts/later';
    let release = (): void => undefined;
    const held = new Promise<void>((resolve) => { release = resolve; });
    yak.answer('PATCH', url, async () => {
        await held;
        yak.props.board.rows[0].effort = 'medium';
    });
    await page.getByTestId('board-model-later').click();
    await page.getByTestId('board-model-later-effort-low').focus();
    await page.keyboard.press('ArrowRight');
    await yak.waitForSent('PATCH', url);
    await page.keyboard.press('ArrowRight');
    await expect(page.getByTestId('board-model-later-effort-medium')).toBeFocused();

    release();
    await expect(page.getByTestId('board-model-later-effort-medium')).toHaveAttribute('aria-checked', 'true');
    await expect(page.getByTestId('board-model-later')).toBeEnabled();
    await page.keyboard.press('ArrowRight');
    expect((await yak.waitForSent('PATCH', url, 2)).body).toEqual({ effort: 'high' });
    await expect(page.getByTestId('board-model-later-effort-high')).toBeFocused();
});
