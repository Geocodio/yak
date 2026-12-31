import { expect, test } from '../support/yak.ts';

const awaiting = 'thread/families/awaiting-repository';
const answer = '/threads/thread01/repository-answer';

test('shows the header and the overview of a thread without a repository', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await yak.open(awaiting);

    await expect(page.getByTestId('thread-no-repository-pill')).toContainText('No repository yet');
    await expect(page.getByTestId('overview-no-sandbox')).toContainText('No sandbox yet. Yak creates one when the repository is known.');
    await expect(page.getByTestId('overview-no-links')).toContainText('Preview, branch and pull request appear here once work starts.');
    for (const absent of ['thread-header-branch', 'thread-dock-toggles', 'thread-message-not-read', 'thread-queued']) {
        await expect(page.getByTestId(absent)).toHaveCount(0);
    }
    await expect(page.getByTestId('thread-state-line-thread01')).toHaveText('Which repository?');
});

test('picks a repository and continues without a reload', async ({ yak, page }) => {
    await yak.open(awaiting);
    await expect(page.getByTestId('repository-start')).toContainText('Pick a repository');
    await page.getByTestId('repository-option').first().click();
    await expect(page.getByTestId('repository-start')).toContainText('Start in acme/web');
    yak.answer('POST', answer, () => {
        yak.props.card = null;
        yak.props.repositoryQuestion = null;
        yak.props.thread.hasRepository = true;
        yak.props.thread.repo = 'acme/web';
    });

    await page.getByTestId('repository-start').click();

    expect((await yak.waitForSent('POST', answer)).body).toEqual({ repos: ['acme/web'] });
    await expect(page.getByTestId('thread-no-repository-pill')).toHaveCount(0);
    await expect(page.getByTestId('card-repository-question')).toHaveCount(0);
});

test('outlines a repository for the keyboard, and not after a click', async ({ yak, page }) => {
    await yak.open(awaiting);
    const option = page.getByTestId('repository-option').first();
    await option.click();
    await page.keyboard.press('Shift');
    await expect(option).toBeFocused();
    await expect(option).toHaveCSS('box-shadow', 'none');
    await expect(option).toHaveCSS('outline-style', 'none');

    await page.keyboard.press('Tab');
    await page.keyboard.press('Shift+Tab');
    await expect(option).toBeFocused();
    await expect(option).toHaveCSS('outline-style', 'solid');
});

test('keeps the card, the error and Another repository when the repository became inactive', async ({ yak, page }) => {
    await yak.open(awaiting);
    await page.getByTestId('repository-option').first().click();
    yak.answer('POST', answer, () => {
        yak.props.errors = { repos: 'acme/web is not active any more.' };
    });

    await page.getByTestId('repository-start').click();

    await expect(page.getByTestId('repository-question-error')).toContainText('acme/web is not active any more.');
    await expect(page.getByTestId('card-repository-question')).toBeVisible();
    await expect(page.getByTestId('repository-other')).toBeVisible();
    await expect(page.getByTestId('repository-cancel')).toBeVisible();
});

test('starts work in another repository picked from the full list', async ({ yak, page }) => {
    await yak.open(awaiting);
    await page.getByTestId('repository-other').click();
    await expect(page.getByTestId('repository-start')).toBeDisabled();
    await page.getByTestId('repository-other-select').selectOption('acme/other');
    await expect(page.getByTestId('repository-start')).toContainText('Start in acme/other');
    yak.answer('POST', answer, () => {
        yak.props.card = null;
        yak.props.repositoryQuestion = null;
    });

    await page.getByTestId('repository-start').click();

    expect((await yak.waitForSent('POST', answer)).body).toEqual({ repos: ['acme/other'] });
    await expect(page.getByTestId('card-repository-question')).toHaveCount(0);
});

test('starts in several repositories: the first pick is the main one and the others join as changes', async ({ yak, page }) => {
    await yak.open(awaiting);
    await page.getByTestId('repository-option').nth(1).click();
    await page.getByTestId('repository-option').nth(0).click();

    await expect(page.getByTestId('repository-start')).toContainText('Start in acme/api and 1 more');
    await expect(page.getByTestId('repository-hint')).toContainText('acme/api is the main repository');
    yak.answer('POST', answer, () => {
        yak.props.card = null;
    });
    await page.getByTestId('repository-start').click();

    expect((await yak.waitForSent('POST', answer)).body).toEqual({ repos: ['acme/api', 'acme/web'] });
});

test('cancels the request from the card', async ({ yak, page }) => {
    await yak.open(awaiting);
    await page.getByTestId('repository-cancel').click();
    yak.answer('POST', /\/threads\/thread01\/repository-answer\/cancel|\/threads\/thread01\/.*cancel/, () => {
        yak.props.card = null;
        yak.props.repositoryQuestion = null;
    });

    await page.getByTestId('repository-cancel-confirm').click();

    await yak.waitForSent('POST', /cancel/);
    await expect(page.getByTestId('card-repository-question')).toHaveCount(0);
});

test('shows no card when no repository is offered, and still the waiting state', async ({ yak, page }) => {
    await yak.open('thread/families/awaiting-repository-none');

    await expect(page.getByTestId('thread-no-repository-pill')).toContainText('No repository yet');
    await expect(page.getByTestId('card-repository-question')).toHaveCount(0);
});

test('keeps a message typed in the composer as queued until work starts', async ({ yak, page }) => {
    await yak.open(awaiting);
    const input = page.getByTestId('thread-composer-input');
    await expect(input).toHaveAttribute('placeholder', 'Add details for Yak. They are sent when work starts.');
    await expect(page.getByTestId('thread-send')).toContainText('Queue');

    await input.fill('Also fix the timezone.');
    yak.answer('POST', /\/threads\/thread01\/messages/, () => {
        yak.props.queuedMessages = [{ id: 1, text: 'Also fix the timezone.', mode: 'queue', source: 'thread', sourceLabel: null, authorName: 'Jane Cooper', sentAt: '2026-03-02T09:30:00+00:00', canSteer: false, canSwitch: false, canRemove: true, canEditText: true, canRaise: false, attachments: [], author: null, position: 1 }];
    });
    await page.getByTestId('thread-send').click();

    await expect(page.getByTestId('thread-queued-messages')).toContainText('Also fix the timezone.');
});

test('scrolls a long repository list so the start button stays reachable on a short window', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1280, height: 720 });
    await yak.open('thread/families/awaiting-repository-many');
    await expect(page.getByTestId('card-repository-question')).toBeVisible();

    await page.getByTestId('thread-conversation-scroller').evaluate((scroller) => {
        scroller.scrollTop = scroller.scrollHeight;
    });

    await expect(page.getByTestId('repository-start')).toBeInViewport();
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 667 }, isMobile: true, hasTouch: true });

    test('shows the pill and the card without the word unknown, and keeps the composer placeholder on one line', async ({ yak, page }) => {
        await yak.open(awaiting);

        await expect(page.getByTestId('thread-phone-pill')).toContainText('No repository yet');
        await expect(page.getByTestId('card-repository-question')).toBeVisible();
        await expect(page.getByText('unknown')).toHaveCount(0);
        await expect(page.getByTestId('thread-send')).toContainText('Queue');
        const input = page.getByTestId('thread-composer-input');
        await expect(input).toHaveAttribute('aria-label', 'Add details for Yak. They are sent when work starts.');
        const fits = await input.evaluate((field: HTMLTextAreaElement) => {
            const probe = document.createElement('span');
            probe.style.cssText = `position:absolute;visibility:hidden;white-space:nowrap;font:${getComputedStyle(field).font}`;
            probe.textContent = field.placeholder;
            document.body.append(probe);
            const result = probe.getBoundingClientRect().width <= field.clientWidth;
            probe.remove();

            return result;
        });
        expect(fits).toBe(true);
    });
});
