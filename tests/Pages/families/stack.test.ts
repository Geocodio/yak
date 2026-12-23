import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';
import { changeStack } from './helpers.ts';

const page_ = 'thread/families/stack';
const row = (page: Page, thread: string) => page.getByTestId(`board-row-${thread}`);
const work = (page: Page, thread: string) => page.getByTestId(`work-row-${thread}`);
const [scout, settings, builder, asker, merger, reader] = ['sct00001', 'set00001', 'bdr00001', 'ask00001', 'mrg00001', 'rdr00001'];

test('shows every sub-thread in the same state on the board and in the overview, and the words of each', async ({ yak, page }) => {
    await yak.open(page_);

    for (const [thread, state] of [[scout, 'working'], [settings, 'waiting'], [builder, 'failed'], [asker, 'needs_you'], [merger, 'done'], [reader, 'starting']]) {
        await expect(row(page, thread)).toHaveAttribute('data-state', state);
        await expect(work(page, thread)).toHaveAttribute('data-state', state === 'waiting' ? 'waiting' : state);
    }

    await expect(row(page, settings)).toContainText('Waits for a free place');
    await expect(row(page, asker).getByTestId('board-row-line')).toContainText('Waits for your answer');
    await expect(row(page, builder).getByTestId('board-entry-failure')).toContainText('Sub-thread builder failed before finishing.');
    await expect(work(page, reader).locator('[aria-hidden="true"]:not(svg)')).toContainText('Starting');
    // The messages of the sub-threads are in the conversation, not in a box of the overview.
    await expect(page.getByTestId('stack-messages')).toHaveCount(0);
    await expect(page.getByText('Messages come from threads')).toHaveCount(0);
});

test('opens a row to read what came back, and offers the ways out of a failed sub-thread', async ({ yak, page }) => {
    await yak.open(page_);

    await row(page, asker).getByTestId('board-row-toggle').click();
    await expect(row(page, asker)).toContainText('Which table should hold it?');
    await row(page, merger).getByTestId('board-row-toggle').click();
    await expect(row(page, merger)).toContainText('Merged into this branch');
    await expect(row(page, merger)).toContainText('Merge conflict resolved');
    await expect(row(page, merger)).toContainText('3 files');

    await row(page, builder).getByTestId('board-row-more').click();
    await expect(page.getByTestId('board-take-over')).toBeVisible();
    await expect(page.getByTestId('board-split')).toBeVisible();
    await expect(page.getByTestId('board-leave-out')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('board-take-over')).toBeHidden();
});

test('opens the run again dialog on a finished sub-thread', async ({ yak, page }) => {
    await yak.open(page_);

    await row(page, merger).getByTestId('board-row-toggle').click();
    await row(page, merger).getByTestId('board-run-again').click();
    await expect(page.getByTestId('board-brief-dialog')).toContainText('again');
    await expect(page.getByTestId('board-brief-text')).toBeVisible();
});

test('opens a sub-thread beside its main thread from the overview', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await yak.open(page_);

    await work(page, scout).getByRole('button').click();
    await expect(page.getByTestId('sub-thread-frame')).toHaveAttribute('src', new RegExp(scout));
});

test('shows a sub-thread result as a collapsed row that opens, and a failure already open', async ({ yak, page }) => {
    await yak.open(page_);
    const result = page.getByTestId('child-result-1');

    await expect(result).toContainText('Read the website README reported back: The first README.md lines');
    await expect(result.getByTestId('child-result-body')).toHaveCount(0);
    await expect(result.getByTestId('child-result-toggle')).toHaveAttribute('aria-expanded', 'false');
    await result.getByTestId('child-result-toggle').click();
    await expect(result.getByTestId('child-result-body')).toContainText('README.md');
    await expect(result.getByTestId('child-result-open')).toContainText('Open sub-thread');
    await expect(page.getByTestId('child-result-2').getByTestId('child-result-body')).toBeVisible();
    await expect(page.getByTestId('child-result-2')).toContainText('Build the client failed: Sub-thread builder failed before finishing.');
});

test('explains why a sub-thread waits and raises the limit by one from its button', async ({ yak, page }) => {
    await yak.open(page_);

    await expect(page.getByTestId('stack-waiting')).toContainText('Settings waits for a free place. One runs at a time.');
    await expect(page.getByTestId('stack-raise-limit')).toContainText('Allow 2 at a time');
    yak.answer('PATCH', '/threads/thread01/stack/limit', () => {
        changeStack(yak, page_, 'thread01', (stack) => {
            stack.limit = { ...stack.limit, current: 2, oneMore: 3 };
        });
    });
    await page.getByTestId('stack-raise-limit').click();

    expect((await yak.waitForSent('PATCH', '/threads/thread01/stack/limit')).body).toMatchObject({ limit: 2 });
    await expect(page.getByTestId('stack-raise-limit')).toContainText('Allow 3 at a time');
});

test('names no number of places when the limit is 0, as many as fit', async ({ yak, page }) => {
    changeStack(yak, page_, 'thread01', (stack) => {
        stack.limit = { ...stack.limit, current: 0, oneMore: null };
    });
    await yak.open(page_);

    await expect(page.getByTestId('stack-waiting')).toContainText('Settings waits for a free place.');
    await expect(page.getByTestId('stack-waiting')).not.toContainText('at a time');
    await expect(page.getByTestId('stack-raise-limit')).toHaveCount(0);
});

test('says nothing about places while every sub-thread that waits is a research one', async ({ yak, page }) => {
    changeStack(yak, page_, 'thread01', (stack) => {
        stack.children = stack.children.filter((child: { kind: string }) => child.kind === 'research').map((child: { state: string }) => ({ ...child, state: 'queued' }));
    });
    await yak.open(page_);

    await expect(work(page, reader)).toBeVisible();
    await expect(page.getByTestId('stack-waiting')).toHaveCount(0);
});

test('changes how many run at once from the menu, with Save and Cancel', async ({ yak, page }) => {
    await yak.open(page_);
    await page.getByTestId('stack-menu').click();
    await page.getByTestId('stack-limit-change').click();
    await expect(page.getByTestId('stack-limit-editor')).toContainText('Running at the same time');
    await expect(page.getByTestId('stack-limit-editor')).toContainText('Max 8');

    await page.getByTestId('stack-limit-increase').click();
    await page.getByTestId('stack-limit-cancel').click();
    await expect(page.getByTestId('stack-limit-editor')).toBeHidden();
    expect(yak.sentTo('PATCH', '/threads/thread01/stack/limit')).toHaveLength(0);

    await page.getByTestId('stack-menu').click();
    await page.getByTestId('stack-limit-change').click();
    await page.getByTestId('stack-limit-increase').click();
    await page.getByTestId('stack-limit-save').click();
    expect((await yak.waitForSent('PATCH', '/threads/thread01/stack/limit')).body).toMatchObject({ limit: 2 });
    await expect(page.getByTestId('stack-limit-editor')).toBeHidden();
});

test('steps from as many as fit down to the largest number, never to one', async ({ yak, page }) => {
    changeStack(yak, page_, 'thread01', (stack) => {
        stack.limit = { ...stack.limit, current: 0, oneMore: null };
    });
    await yak.open(page_);
    await page.getByTestId('stack-menu').click();
    await page.getByTestId('stack-limit-change').click();

    await expect(page.getByTestId('stack-limit-value')).toContainText('As many as fit');
    await expect(page.getByTestId('stack-limit-increase')).toBeDisabled();
    await page.getByTestId('stack-limit-decrease').click();
    await expect(page.getByTestId('stack-limit-value')).toHaveText('8');
    await page.getByTestId('stack-limit-save').click();
    expect((await yak.waitForSent('PATCH', '/threads/thread01/stack/limit')).body).toMatchObject({ limit: 8 });
});

test('stops the stack after a confirmation', async ({ yak, page }) => {
    await yak.open(page_);
    await page.getByTestId('stack-menu').click();
    await page.getByTestId('stack-stop').click();
    await page.getByTestId('stack-stop-confirm').click();

    await yak.waitForSent('POST', '/threads/thread01/stack/stop');
    await expect(page.getByTestId('stack-stop-confirm')).toBeHidden();
});

test('opens the Add a sub-thread dialog from the menu with the kinds explained and quiet password-manager attributes', async ({ yak, page }) => {
    await yak.open(page_);
    await page.getByTestId('stack-menu').click();
    await page.getByTestId('stack-add').click();
    const dialog = page.getByTestId('stack-add-dialog');

    await expect(dialog).toContainText('Add a sub-thread');
    await expect(dialog).toContainText('Sub-thread of Ship the importer');
    await expect(page.getByTestId('stack-add-kind-implement')).toContainText('Implement');
    await expect(page.getByTestId('stack-add-kind-description')).toContainText('Makes the change on its own branch and hands back a summary.');
    await expect(page.getByTestId('stack-add-notice')).toContainText('1 of 1 sub-threads are awake. This one waits for a free slot.');
    await page.getByTestId('stack-add-kind-research').click();
    await expect(page.getByTestId('stack-add-kind-description')).toContainText("Reads and investigates in the main thread's sandbox, then writes up what it found.");
    // A research sub-thread has no sandbox of its own, so it never waits for a place.
    await expect(page.getByTestId('stack-add-notice')).toHaveCount(0);
    await page.getByTestId('stack-add-kind-mockup').click();
    await expect(page.getByTestId('stack-add-kind-description')).toContainText('Builds a visual mockup on its own branch for you to review.');
    await page.getByTestId('stack-add-kind-general').click();
    await expect(page.getByTestId('stack-add-kind-description')).toContainText('Any other work, in its own sandbox. No branch.');
    await expect(page.getByTestId('stack-add-notice')).toContainText('1 of 1 sub-threads are awake. This one waits for a free slot.');
    await expect(page.getByTestId('stack-add-name')).toHaveAttribute('placeholder', 'reverb-events');
    await expect(page.getByTestId('stack-add-submit')).toContainText('Start sub-thread');
    for (const field of ['stack-add-name', 'stack-add-brief']) {
        const element = page.getByTestId(field);
        await expect(element).toHaveAttribute('autocomplete', 'off');
        await expect(element).toHaveAttribute('data-1p-ignore', /.*/);
        await expect(element).toHaveAttribute('data-lpignore', 'true');
        expect(await element.getAttribute('name')).not.toBe('name');
    }
    await page.getByTestId('stack-add-model').click();
    await expect(page.getByTestId('stack-add-model-menu')).toBeVisible();
});

test('shows the work first in the overview once a sub-thread exists, and no work while there is none', async ({ yak, page }) => {
    await yak.open(page_);
    const workTop = (await page.getByTestId('overview-work').boundingBox())!.y;
    const environmentTop = (await page.getByTestId('environment-panel').boundingBox())!.y;
    expect(workTop).toBeLessThan(environmentTop);

    await yak.open('thread/families/single-repository');
    await expect(page.getByTestId('environment-panel')).toBeVisible();
    await expect(page.getByTestId('overview-work')).toHaveCount(0);
});

test('renders every sub-thread past the cap of 12 without clamping', async ({ yak, page }) => {
    await yak.open(page_, (props) => {
        const [first] = props.board!.rows;
        props.board!.rows = Array.from({ length: 13 }, (_, index) => ({ ...first, key: `part${index}`, threadId: `cl${String(index).padStart(6, '0')}`, name: `part${index}` }));
    });

    await expect(page.locator('[data-testid^="work-row-"]')).toHaveCount(13);
});

test('a sub-thread with a long name never makes the overview scroll sideways', async ({ yak, page }) => {
    const name = 'Move every checkout service to the new address format and keep the old one readable';
    await yak.open(page_, (props) => {
        for (const child of props.board!.rows) {
            child.name = name;
        }
    });
    await expect(work(page, builder)).toContainText(name);

    expect(await work(page, builder).evaluate((item) => {
        const overview = item.closest('.overflow-y-auto') as HTMLElement;

        return overview.scrollWidth - overview.clientWidth;
    })).toBe(0);
});

test('names the main thread in the header of a sub-thread page', async ({ yak, page }) => {
    await yak.open('thread/families/sub-thread');

    await expect(page.getByTestId('thread-breadcrumb-parent')).toBeVisible();
});
