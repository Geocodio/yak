import { expect, test } from '../support/yak.ts';
import { changeStack } from './helpers.ts';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Json = any;

const page_ = 'thread/families/stack';
const [scout, settings] = ['sct00001', 'set00001'];
const failStart = (stack: Json, ...threads: string[]): void => stack.children.filter((child: Json) => threads.includes(child.id)).forEach((child: Json) => Object.assign(child, { state: 'failed', queued: false, startFailedAt: '2026-12-19T12:00:00Z' }));

test('a sub-thread that could not start is started again from the main thread', async ({ yak, page }) => {
    await yak.open(page_);
    await expect(page.getByTestId(`board-row-${settings}`)).toBeVisible();
    await expect(page.getByTestId('thread-cards')).toHaveCount(0);
    changeStack(yak, page_, 'thread01', (stack) => failStart(stack, settings));
    await yak.open(page_);

    const bar = page.getByTestId('failed-start-bar');
    await expect(bar.getByTestId('failed-start-title')).toHaveText('Settings could not start');
    await expect(bar).toContainText('Sandbox problem since Dec 19');
    yak.answer('POST', `/threads/${settings}/rerun`, () => {
        changeStack(yak, page_, 'thread01', (stack) => Object.assign(stack.children.find((child: Json) => child.id === settings), { state: 'starting' }));
    });
    await bar.getByRole('button', { name: 'Try again' }).click();

    await yak.waitForSent('POST', `/threads/${settings}/rerun`);
    await expect(bar.getByTestId('failed-start-title')).toHaveText('Starting Settings');
    await expect(bar.getByRole('button')).toHaveCount(0);
});

test('two that could not start share one bar, and both close', async ({ yak, page }) => {
    changeStack(yak, page_, 'thread01', (stack) => failStart(stack, scout, settings));
    await yak.open(page_);

    const bar = page.getByTestId('failed-start-bar');
    await expect(bar.getByTestId('failed-start-title')).toHaveText('2 sub-threads could not start');
    await expect(bar.getByRole('button', { name: 'Try both again' })).toBeVisible();
    await bar.getByRole('button', { name: 'Close both' }).click();

    await yak.waitForSent('POST', `/threads/${scout}/close`);
    await yak.waitForSent('POST', `/threads/${settings}/close`);
});

test('a person who cannot steer the thread sees no bar', async ({ yak, page }) => {
    changeStack(yak, page_, 'thread01', (stack) => {
        failStart(stack, settings);
        stack.canDrive = false;
    });
    await yak.open(page_);

    await expect(page.getByTestId(`board-row-${settings}`)).toBeVisible();
    await expect(page.getByTestId('failed-start-bar')).toHaveCount(0);
});

test('on a phone the buttons are under the text and large enough to press', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    changeStack(yak, page_, 'thread01', (stack) => failStart(stack, settings));
    await yak.open(page_);

    const text = await page.getByTestId('failed-start-title').boundingBox();
    const button = await page.getByTestId('failed-start-retry').boundingBox();
    expect(button?.height).toBeGreaterThanOrEqual(44);
    expect(button?.y ?? 0).toBeGreaterThan((text?.y ?? 0) + (text?.height ?? 0));
});
