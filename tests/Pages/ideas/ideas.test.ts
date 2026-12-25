import { expect, test } from '../support/yak.ts';

const everyState = 'ideas/every-state';
const cover = /\/files\/.*\/raw/;
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');

test.beforeEach(async ({ page }) => {
    await page.clock.setFixedTime('2026-03-02T09:30:00Z');
});

test.describe('the Ideas page', () => {
    test('shows only the box and one sentence while there are no ideas', async ({ yak, page }) => {
        await yak.open('ideas/empty');

        await expect(page.getByTestId('idea-box')).toBeVisible();
        await expect(page.getByTestId('ideas-empty')).toBeVisible();
        await expect(page.getByTestId('ideas-list')).toHaveCount(0);
        await expect(page.getByTestId('ideas-let-go')).toHaveCount(0);
        await expect(page.getByTestId('rail-ideas-dot')).toHaveCount(0);
    });

    test('shows the idea that woke up on top and one state on each card', async ({ yak, page }) => {
        await yak.open(everyState);

        await expect(page.getByTestId('ideas-awake')).toContainText('You asked to see this again today.');
        await expect(page.getByTestId('ideas-awake')).toContainText('Rested for 5 weeks');
        await expect(page.getByTestId('rail-ideas-dot')).toBeVisible();
        await expect(page.getByTestId('idea-state')).toHaveText(['2 minutes ago', 'Yak is working', 'Asks you something', 'Priya · 3 days ago', 'Rests until April 1', 'Rests until you open it']);
        await expect(page.getByRole('link', { name: 'Dark invoices' })).toHaveAttribute('href', '/threads/dream002');
    });

    test('shows the title when the picture does not load', async ({ yak, page }) => {
        await yak.open(everyState);

        const card = page.getByTestId('idea-dream002');
        await expect(card.getByTestId('idea-cover-title')).toHaveText('Dark invoices');
        await expect(card.getByTestId('idea-cover')).toHaveCount(0);
    });

    test('shows the picture when it loads', async ({ yak, page }) => {
        await page.route(cover, (route) => route.fulfill({ body: png, contentType: 'image/png' }));
        await yak.open(everyState);

        await expect(page.getByTestId('idea-dream002').getByTestId('idea-cover')).toBeVisible();
    });

    test('starts an idea for the person alone', async ({ yak, page }) => {
        await yak.open('ideas/empty');
        await page.getByTestId('idea-text').fill('What if customers could rename in bulk?');
        await page.getByTestId('idea-text').press('Enter');

        expect((await yak.waitForSent('POST', '/threads')).body).toEqual({ mode: 'idea', description: 'What if customers could rename in bulk?', visibility: 'private' });
    });

    test('grows with the text up to a limit, and Shift+Enter adds a line', async ({ yak, page }) => {
        await yak.open('ideas/empty');
        const text = page.getByTestId('idea-text');
        const hiddenHeight = () => text.evaluate((element) => element.scrollHeight - element.clientHeight);
        const height = () => text.evaluate((element) => element.clientHeight);
        const emptyHeight = await height();

        await text.fill('What if customers could rename in bulk?');
        await text.press('Shift+Enter');
        await text.pressSequentially('And undo it?');

        await expect(text).toHaveValue('What if customers could rename in bulk?\nAnd undo it?');
        await expect.poll(height).toBeGreaterThan(emptyHeight);
        expect(await hiddenHeight()).toBe(0);

        await text.fill('What if customers could rename in bulk? '.repeat(100));
        await expect.poll(height).toBe(240);
        expect(await hiddenHeight()).toBeGreaterThan(0);
    });

    test('opens the start form with the text when the idea cannot start', async ({ yak, page }) => {
        await yak.open('new-thread/ready');
        const { repos, picker, defaultRepo, defaultVisibility, lastPicks } = yak.props;
        await yak.open('ideas/empty', (props) => {
            props.newThread = { repos, picker, defaultRepo, defaultVisibility, lastPicks };
        });
        yak.answer('POST', '/threads', () => {
            yak.props.errors = { claude_account_id: 'No usable Claude account.' };
        });
        // The server says an error once, in the answer to the form.
        yak.answer('GET', '/ideas', () => {
            yak.props.errors = {};
        });

        await page.getByTestId('idea-text').fill('What if customers could rename in bulk?');
        await page.getByTestId('idea-start').click();

        const dialog = page.getByTestId('new-thread-dialog');
        await expect(dialog.getByTestId('start-thread-description')).toHaveValue('What if customers could rename in bulk?');
        await expect(dialog.getByTestId('start-mode-idea')).toHaveAttribute('aria-pressed', 'true');
    });

    test('asks for no GitHub account in the start form of an idea', async ({ yak, page }) => {
        await yak.open('home/connect');
        const { repos, picker, defaultRepo, defaultVisibility, lastPicks, repositoryAccess } = yak.props;
        await yak.open('ideas/empty', (props) => {
            props.newThread = { repos, picker, defaultRepo, defaultVisibility, lastPicks };
            props.repositoryAccess = repositoryAccess;
        });
        yak.answer('POST', '/threads', () => {
            yak.props.errors = { claude_account_id: 'No usable Claude account.' };
        });
        yak.answer('GET', '/ideas', () => {
            yak.props.errors = {};
        });

        await page.getByTestId('idea-text').fill('What if customers could rename in bulk?');
        await page.getByTestId('idea-start').click();

        const dialog = page.getByTestId('new-thread-dialog');
        await expect(dialog.getByTestId('start-mode-idea')).toHaveAttribute('aria-pressed', 'true');
        await expect(dialog.getByTestId('repository-access')).toHaveCount(0);
    });

    test('lets an idea go with an Undo, and brings one back', async ({ yak, page }) => {
        await yak.open(everyState);
        yak.answer('PUT', '/threads/dream002/idea', ({ body }) => {
            yak.props.ideas.data = body.action === 'let_go' ? yak.props.ideas.data.filter(({ id }: { id: string }) => id !== 'dream002') : yak.props.ideas.data;
            yak.props.letGoCount = body.action === 'let_go' ? 3 : 2;
        });

        await page.getByTestId('idea-dream002').getByTestId('idea-menu').click();
        await page.getByTestId('idea-menu-let-go').click();
        await expect(page.getByTestId('idea-dream002')).toHaveCount(0);
        await expect(page.getByTestId('ideas-let-go-toggle')).toHaveText('3 ideas let go');

        await page.getByRole('button', { name: 'Undo' }).click();
        await expect.poll(() => yak.sentTo('PUT', '/threads/dream002/idea').at(-1)?.body.action).toBe('bring_back');

        await page.getByTestId('ideas-let-go-toggle').click();
        await page.getByRole('button', { name: 'Bring back A desktop widget' }).click();
        expect((await yak.waitForSent('PUT', '/threads/dream008/idea')).body).toEqual({ action: 'bring_back' });
    });

    test('says that an action failed and keeps the idea', async ({ yak, page }) => {
        await yak.open(everyState);
        yak.answer('PUT', '/threads/dream002/idea', { status: 500, body: 'no' });

        await page.getByTestId('idea-dream002').getByTestId('idea-menu').click();
        await page.getByTestId('idea-menu-let-go').click();

        await expect(page.getByLabel('Notifications').getByText('Something went wrong on the server.')).toBeVisible();
        await expect(page.getByTestId('idea-dream002')).toBeVisible();
    });

    test('offers the same days for Not now, and takes only a day after today', async ({ yak, page }) => {
        await yak.open(everyState);
        await page.getByTestId('idea-not-now').click();

        await expect(page.getByTestId('idea-rest-week')).toContainText('March 9');
        await expect(page.getByTestId('idea-rest-month')).toContainText('April 2');
        await page.getByTestId('idea-rest-date').fill('2026-03-02');
        await expect(page.getByText('Pick a day after today.')).toBeVisible();
        await expect(page.getByTestId('idea-rest-day')).toBeDisabled();

        await page.getByTestId('idea-rest-date').fill('2026-05-20');
        await page.getByTestId('idea-rest-day').click();
        expect((await yak.waitForSent('PUT', '/threads/dream001/idea')).body).toEqual({ action: 'rest', until: '2026-05-20', timezone: 'UTC' });
        await expect(page.getByTestId('idea-rest-dialog')).toHaveCount(0);
        await expect(page.getByText('Rests until May 20')).toBeVisible();
    });
});

test('an idea rests from the menu of its thread, and only an arrival counts as opening it', async ({ yak, page }) => {
    await yak.open('ideas/thread');
    expect((await yak.waitForSent('POST', '/threads/dream010/seen')).query).toEqual({ opened: '1' });

    await page.getByTestId('thread-menu').click();
    await page.getByTestId('thread-menu-rest').click();
    await page.getByTestId('idea-rest-open').click();
    expect((await yak.waitForSent('PUT', '/threads/dream010/idea')).body).toMatchObject({ action: 'rest', until: null });

    await page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
    expect((await yak.waitForSent('POST', '/threads/dream010/seen', 2)).query).toEqual({});
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('the page is in the navigation', async ({ yak, page }) => {
        await yak.open(everyState);
        await page.getByTestId('mobile-nav-trigger').click();

        await expect(page.getByTestId('section-panel-operations').getByRole('link', { name: 'Ideas' })).toHaveAttribute('href', '/ideas');
    });
});

test('an idea opened in a background tab counts as opened once the person looks at it', async ({ yak, page }) => {
    await page.addInitScript(() => Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'hidden' }));
    await yak.open('ideas/thread');
    await expect(page.getByTestId('thread-composer-input')).toBeVisible();
    expect(yak.sentTo('POST', '/threads/dream010/seen')).toEqual([]);

    await page.evaluate(() => {
        Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'visible' });
        document.dispatchEvent(new Event('visibilitychange'));
    });
    await page.clock.runFor(100);
    expect((await yak.waitForSent('POST', '/threads/dream010/seen')).query).toEqual({ opened: '1' });
});
