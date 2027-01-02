import type { Page } from 'playwright/test';
import { pngBase64 } from '../composer/helpers.ts';
import { expect, savedPage, test } from '../support/yak.ts';

/** Whether the element sits inside the viewport. */
const isInView = (page: Page, selector: string) => page.evaluate((query) => {
    const box = document.querySelector(query)?.getBoundingClientRect();

    return box !== undefined && box.top >= 0 && box.bottom <= window.innerHeight;
}, selector);

test.describe('a thread with two walkthrough versions', () => {
    test('shows each version where it was recorded', async ({ yak, page }) => {
        await yak.open('thread/conversation/walkthroughs');

        await expect(page.locator('[data-testid="earlier-walkthrough"][data-number="1"]')).toBeAttached();
        await expect(page.locator('[data-testid="thread-walkthrough"][data-number="2"]')).toBeAttached();
        await expect(page.getByTestId('walkthrough-latest')).toBeAttached();
        await expect(page.getByTestId('earlier-walkthrough-media')).toHaveCount(0);
        const isInOrder = await page.evaluate(() => {
            const earlier = document.querySelector('[data-testid="earlier-walkthrough"]') as Element;
            const latest = document.querySelector('[data-testid="thread-walkthrough"]') as Element;
            const reply = [...document.querySelectorAll('[data-testid="thread-conversation-scroller"] p')].find((element) => element.textContent === 'Reply 2.') as Element;

            return Boolean(earlier.compareDocumentPosition(reply) & Node.DOCUMENT_POSITION_FOLLOWING) && Boolean(reply.compareDocumentPosition(latest) & Node.DOCUMENT_POSITION_FOLLOWING);
        });
        expect(isInOrder).toBe(true);

        await page.getByTestId('earlier-walkthrough-toggle').click();

        await expect(page.getByTestId('earlier-walkthrough-media').locator('video')).toBeVisible();
    });

    test('links the latest walkthrough from the overview sidebar', async ({ yak, page }) => {
        await yak.open('thread/conversation/walkthroughs');

        await expect(page.getByTestId('environment-walkthrough')).toContainText('Version 2');
        await expect(page.getByTestId('environment-walkthrough-earlier')).toContainText('1 earlier');
        await page.getByTestId('environment-walkthrough-play').click();

        await expect.poll(() => isInView(page, '[data-testid="thread-walkthrough"]')).toBe(true);
    });

    test('leaves the length out of the overview sidebar when it is unknown', async ({ yak, page }) => {
        await yak.open('thread/conversation/walkthroughs', (props) => {
            props.walkthrough!.video!.durationSeconds = 0;
            props.walkthrough!.video!.chapters = [{ title: 'Orders', startSeconds: 0 }];
        });

        await expect(page.getByTestId('environment-walkthrough-play')).toHaveAccessibleName('Play walkthrough 2');
        await expect(page.getByTestId('environment-walkthrough')).toContainText('1 chapter');
        await expect(page.getByTestId('environment-walkthrough')).not.toContainText('0:00');
    });

    test('opens a shared message link scrolled to that message', async ({ yak, page }) => {
        await yak.open('thread/conversation/walkthroughs', undefined, '/threads/thread01#message-m5:0');

        await expect(page.locator('[id="message-m5:0"]')).toBeVisible();
        await expect(page.locator('[id="message-m5:0"]').getByTestId('thread-message-link')).toHaveAttribute('href', '#message-m5:0');
        await expect.poll(() => isInView(page, '[id="message-m5:0"]')).toBe(true);
    });

    test('unfolds the earlier walkthrough a shared link names', async ({ yak, page }) => {
        await yak.open('thread/conversation/walkthroughs', undefined, '/threads/thread01#walkthrough-1');

        await expect(page.getByTestId('earlier-walkthrough-media').locator('video')).toBeVisible();
        await expect.poll(() => isInView(page, '#walkthrough-1')).toBe(true);
    });

    test('opens a latest-walkthrough link at the newest version', async ({ yak, page }) => {
        await yak.open('thread/conversation/walkthroughs', undefined, '/threads/thread01#walkthrough-latest');

        await expect.poll(() => isInView(page, '#walkthrough-2')).toBe(true);
        await page.getByTestId('walkthrough-link-menu').click();

        await expect(page.getByText('Copy link to walkthrough 2')).toBeVisible();
        await expect(page.getByText('Copy link to the latest walkthrough')).toBeVisible();
    });
});

test('shows the checks of a recording with a ticking timer and not as a second list', async ({ yak, page }) => {
    const savedAt = Date.parse(savedPage('thread/conversation/walkthrough-recording').savedAt);
    await yak.open('thread/conversation/walkthrough-recording', (props) => {
        props.walkthrough!.recordingStartedAt = new Date(savedAt - 90_000).toISOString();
    });
    // The installed clock runs in real time; holding it makes each reading exact.
    await page.clock.pauseAt(savedAt + 60_000);

    const steps = page.getByTestId('walkthrough-recording-steps').locator('li');
    await expect(page.getByTestId('walkthrough-recording')).toContainText('Recording walkthrough');
    await expect(steps).toHaveText([/The note shows when you hover an earlier option/, /Archived options show the note too/, /Film the walkthrough/]);
    await expect(steps.nth(0)).toHaveAttribute('data-state', 'done');
    await expect(steps.nth(1)).toHaveAttribute('data-state', 'active');
    await expect(steps.nth(2)).toHaveAttribute('data-state', 'pending');
    await expect(page.getByTestId('walkthrough-recording-fixed')).toHaveCount(1);
    await expect(page.getByTestId('steps-card')).toHaveCount(0);
    await expect(page.getByTestId('walkthrough-recording-timer')).toHaveText('2:30');

    await page.clock.fastForward(5000);

    await expect(page.getByTestId('walkthrough-recording-timer')).toHaveText('2:35');
});

test('leaves a finished video alone once the recording it watched is done', async ({ yak, page }) => {
    await yak.open('thread/conversation/walkthrough-recording');
    await expect(page.getByTestId('walkthrough-recording')).toBeVisible();

    // The server finishes the recording; the page finds out with its next reload of the props.
    Object.assign(yak.props, savedPage('thread/conversation/walkthrough-recorded').props);
    await page.clock.fastForward(8000);

    const video = page.getByTestId('walkthrough-video').locator('video');
    await expect(video).toBeVisible();
    await expect(page.getByTestId('walkthrough-recording')).toHaveCount(0);
    const source = await video.getAttribute('src');

    // Later reloads of the props keep the same element, so a playing video does not start over.
    await video.evaluate((element) => element.setAttribute('data-mark', 'same'));
    await page.clock.fastForward(9000);

    await expect(video).toHaveAttribute('data-mark', 'same');
    await expect(video).toHaveAttribute('src', source as string);
});

test('shows each research report after the run that wrote it and a sidebar row that scrolls to the newest', async ({ yak, page }) => {
    await yak.open('thread/conversation/research');
    const reports = page.getByTestId('thread-research-report');

    await expect(reports).toHaveCount(2);
    await expect(reports.first()).toContainText('Which HTTP client retries idempotent requests');
    await expect(reports.first()).toContainText('7 clients');
    await expect(reports.first()).toContainText('6 min read');
    await expect(reports.last()).toContainText('with Guzzle added');
    await expect(page.getByTestId('environment-research-report')).toContainText('with Guzzle added');

    const tops = await Promise.all([page.getByText('Reply 40.'), reports.first(), page.getByText('Guzzle is in the report now.'), reports.last()].map(async (part) => (await part.boundingBox())?.y ?? NaN));
    expect(tops).toEqual([...tops].sort((one, other) => one - other));

    await reports.first().scrollIntoViewIfNeeded();
    await page.getByTestId('environment-research-report-show').click();

    await expect.poll(() => isInView(page, '#research-report-latest')).toBe(true);
});

test('skips the filming and stops the recording from its card', async ({ yak, page }) => {
    await yak.open('thread/conversation/walkthrough-recording');
    const card = page.getByTestId('walkthrough-recording');
    let isSkipSent = () => {};
    const skipAnswer = new Promise<void>((resolve) => {
        isSkipSent = resolve;
    });
    yak.answer('POST', '/threads/thread01/walkthrough/skip-filming', async () => {
        await skipAnswer;
        Object.assign(yak.props.walkthrough!, { isFilmingSkipped: true, canSkipFilming: false });
    });

    await card.getByRole('button', { name: 'Skip filming' }).click();

    await expect(page.getByTestId('walkthrough-skip-filming')).toContainText('Skipping…');
    await expect(page.getByTestId('walkthrough-stop')).toBeDisabled();
    isSkipSent();
    await expect(card).toContainText('Checking the change, no video');
    await expect(page.getByTestId('walkthrough-skip-filming')).toHaveCount(0);

    await card.getByRole('button', { name: 'Stop' }).click();

    await yak.waitForSent('POST', '/threads/thread01/stop');
});

test('offers only Stop once filming has started', async ({ yak, page }) => {
    await yak.open('thread/conversation/walkthrough-recording', (props) => {
        props.walkthrough!.canSkipFilming = false;
    });
    await expect(page.getByTestId('walkthrough-stop')).toBeVisible();
    await expect(page.getByTestId('walkthrough-skip-filming')).toHaveCount(0);
});

test('gives a reader no buttons on a recording', async ({ yak, page }) => {
    await yak.open('thread/conversation/walkthrough-recording', (props) => {
        props.composer.state = 'readonly';
    });
    await expect(page.getByTestId('walkthrough-recording')).toBeVisible();
    await expect(page.getByTestId('walkthrough-stop')).toHaveCount(0);
});

test('screenshots open in a viewer that the arrows and arrow keys step through', async ({ yak, page }) => {
    await page.route('**/shots/*', (route) => (route.request().url().includes('gone') ? route.fulfill({ status: 404 }) : route.fulfill({ body: Buffer.from(pngBase64, 'base64'), contentType: 'image/png' })));
    await yak.open('thread/conversation/walkthroughs', (props) => {
        props.walkthrough!.screenshots = [{ url: '/shots/list.png', caption: 'The ticket list' }, { url: '/shots/form.png', caption: null }, { url: '/shots/gone.png', caption: 'The message field' }];
    });
    const viewer = page.getByTestId('media-lightbox');

    await page.getByRole('button', { name: 'Open The ticket list full size' }).click();
    await expect(viewer.getByRole('img', { name: 'The ticket list' })).toBeVisible();
    await expect(viewer).toContainText('1 / 3');
    await expect(page.getByTestId('media-lightbox-prev')).toBeDisabled();

    await page.keyboard.press('ArrowRight');
    await expect(viewer).toContainText('2 / 3');
    await page.getByTestId('media-lightbox-next').click();
    await expect(viewer).toContainText('3 / 3');
    await expect(page.getByTestId('media-lightbox-image-failed')).toBeVisible();
    await page.keyboard.press('ArrowLeft');
    await expect(viewer.getByRole('img', { name: 'Screenshot' })).toBeVisible();

    await page.keyboard.press('Escape');
    await expect(viewer).toHaveCount(0);
});
