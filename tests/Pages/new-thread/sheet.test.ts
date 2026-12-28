import type { Page } from 'playwright/test';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';
import { boxOf, phone } from '../phone/helpers.ts';

/** The saved start screen holds the data that the new-thread dialog asks for. */
function dialogData(props: Record<string, unknown>): void {
    const { repos, picker, defaultRepo, lastPicks } = savedPage('home/start').props;
    props.newThread = { repos, picker, defaultRepo, lastPicks };
}

test.describe('new thread on a phone', () => {
    test.use(phone);

    test('opens as a bottom sheet with a close button and a wide Start at its bottom', async ({ yak, page }) => {
        await yak.open('thread/phone/running', dialogData);
        await page.evaluate(() => window.dispatchEvent(new CustomEvent('yak:open-new-thread')));
        const sheet = page.getByTestId('new-thread-dialog');
        await expect(sheet).toBeVisible();
        await expect(sheet.getByTestId('start-thread-description')).toBeFocused();

        // The sheet slides up; it rests on the bottom edge of the screen.
        await expect.poll(async () => { const { y, height } = await boxOf(sheet); return Math.round(y + height); }).toBe(844);
        const [box, start] = [await boxOf(sheet), await boxOf(sheet.getByTestId('start-thread-submit'))];
        expect(box.width).toBe(390);
        expect(start.width).toBeGreaterThan(330);
        expect(box.y + box.height - (start.y + start.height)).toBeLessThan(40);

        await sheet.getByTestId('new-thread-close').click();
        await expect(sheet).toBeHidden();
    });
});

test.describe('new thread on a folded iPhone Duo', () => {
    // The app keeps the page clear of the clock beside it, so the page is narrower than the screen.
    test.use({ viewport: { width: 382, height: 678 }, isMobile: true, hasTouch: true });

    test('the form keeps its choices on one row, and all of it shows above the keyboard, also when iOS moved the page', async ({ yak, page }) => {
        await yak.open('thread/phone/running', (props) => {
            dialogData(props);
            Object.assign(props.newThread as object, { hasLinear: true });
        });
        await page.evaluate(() => window.dispatchEvent(new CustomEvent('yak:open-new-thread')));
        const sheet = page.getByTestId('new-thread-dialog');
        const description = sheet.getByTestId('start-thread-description');
        await expect(description).toBeFocused();
        const middle = async (id: string) => { const { y, height } = await boxOf(sheet.getByTestId(id)); return Math.round(y + height / 2); };
        // The sheet slides up, so the two are only equal once it stands still.
        await expect.poll(async () => await middle('start-visibility-team') - await middle('start-mode-fix')).toBe(0);
        await expect(sheet.getByTestId('new-thread-linear')).toBeVisible();

        for (const offset of [0, 120, 265]) {
            await page.evaluate((offset) => {
                Object.defineProperty(window.visualViewport, 'height', { configurable: true, get: () => window.innerHeight - 265 });
                Object.defineProperty(window.visualViewport, 'offsetTop', { configurable: true, get: () => offset });
                window.visualViewport?.dispatchEvent(new Event('resize'));
            }, offset);
            await expect.poll(async () => { const { y, height } = await boxOf(sheet); return [y >= offset, Math.round(y + height)]; }).toEqual([true, offset + 413]);
            const [text, start] = [await boxOf(description), await boxOf(sheet.getByTestId('start-thread-submit'))];
            expect(text.y).toBeGreaterThan(offset);
            expect(start.y + start.height).toBeLessThanOrEqual(offset + 413);
        }
    });
});

test('a desktop opens the form at once from the data it read ahead, while the page and a newer answer are slow', async ({ yak, page }) => {
    await yak.open('thread/working', dialogData);
    await yak.waitForSent('GET', '/threads/new/form');
    await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    const visits = yak.sentTo('GET', '/threads/thread01').length;
    yak.answer('GET', '/threads/new/form', () => new Promise(() => {}));

    await page.keyboard.press('Meta+Shift+o');

    await expect(page.getByTestId('new-thread-dialog').getByTestId('start-thread-description')).toBeFocused();
    // The data of the form never runs the page behind it again.
    expect(yak.sentTo('GET', '/threads/thread01')).toHaveLength(visits);
});

test('a desktop opens the dialog before its data is there, and then shows the form', async ({ yak, page }) => {
    let answer = (): void => {};
    const held = new Promise<void>((resolve) => (answer = resolve));
    yak.answer('GET', '/threads/new/form', async () => {
        await held;
    });
    await yak.open('home/start', dialogData);
    await page.keyboard.press('Meta+Shift+o');
    const dialog = page.getByTestId('new-thread-dialog');
    await expect(dialog.getByTestId('new-thread-loading')).toBeVisible();

    answer();
    await expect(dialog.getByTestId('start-thread-description')).toBeFocused();
    await expect(dialog.getByTestId('new-thread-loading')).toHaveCount(0);
});

test('another page reads the data of the form again, because a started thread or a setting changes it', async ({ yak, page }) => {
    yak.serve('shell/repositories', dialogData);
    await yak.open('home/start', dialogData);
    await yak.waitForSent('GET', '/threads/new/form');
    await page.getByTestId('rail-operations').click();
    await page.getByTestId('sidebar').locator('a[href="/repos"]').click();
    await expect(page).toHaveURL(/\/repos$/);
    await yak.waitForSent('GET', '/threads/new/form', 2);
});

test('a default visibility saved on the page the person is on reaches the form', async ({ yak, page }) => {
    await yak.open('settings/profile', (props) => {
        dialogData(props);
        props.newThread.defaultVisibility = 'team';
    });
    await yak.waitForSent('GET', '/threads/new/form');
    yak.answer('PATCH', '/settings/profile/default-thread-visibility', () => {
        yak.props.newThread.defaultVisibility = 'private';
    });
    await page.getByRole('group', { name: 'New threads start as' }).getByRole('button', { name: 'Only me' }).click();
    await yak.waitForSent('GET', '/threads/new/form', 2);

    // The read of the opening never answers: the form has the new default without it.
    await page.keyboard.press('Meta+Shift+o');
    await expect(page.getByTestId('new-thread-dialog').getByTestId('start-visibility-private')).toHaveAttribute('aria-pressed', 'true');
});

for (const [shown, arrives, expected] of [['team', 'private', 'private'], ['private', 'team', 'private']]) {
    test(`a form that is open on ${shown} is ${expected} after a default of ${arrives} arrives`, async ({ yak, page }) => {
        await yak.open('home/start', (props) => {
            dialogData(props);
            props.newThread.defaultVisibility = shown;
        });
        await yak.waitForSent('GET', '/threads/new/form');
        await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        let answer = (): void => {};
        const held = new Promise<void>((resolve) => (answer = resolve));
        yak.answer('GET', '/threads/new/form', async () => {
            await held;
            Object.assign(yak.props.newThread, { defaultVisibility: arrives, defaultRepo: null });
        });
        await page.keyboard.press('Meta+Shift+o');
        const dialog = page.getByTestId('new-thread-dialog');
        await expect(dialog.getByTestId(`start-visibility-${shown}`)).toHaveAttribute('aria-pressed', 'true');

        const answered = page.waitForResponse((response) => new URL(response.url()).pathname === '/threads/new/form');
        answer();
        await answered;
        await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        await expect(dialog.getByTestId(`start-visibility-${expected}`)).toHaveAttribute('aria-pressed', 'true');
    });
}

test.describe('when newer data arrives in the open form', () => {
    const repo = (page: Page) => page.getByTestId('new-thread-dialog').getByTestId('start-thread-repo');
    const storedDraft = (page: Page) => page.evaluate(() => JSON.parse(localStorage.getItem('yak.newThreadDraft') ?? 'null'));

    /** Opens the dialog on the data read ahead. The answer to the read of the opening waits for the returned function. */
    async function openOnEarlierData(yak: Yak, page: Page, newer: Record<string, unknown>, options: Record<string, unknown> = {}, earlier: Record<string, unknown> = {}): Promise<() => Promise<void>> {
        const { repos, picker, defaultRepo } = savedPage('new-thread/ready').props;
        await yak.open('thread/working', (props) => void Object.assign(props, { newThread: { repos, picker, defaultRepo, defaultVisibility: 'team', lastPicks: null, ...earlier } }));
        await yak.waitForSent('GET', '/threads/new/form');
        await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        let answer = (): void => {};
        const held = new Promise<void>((resolve) => (answer = resolve));
        yak.answer('GET', '/threads/new/form', async () => {
            await held;
            Object.assign(yak.props.newThread, { repos, ...newer });
        });
        await page.evaluate((detail) => window.dispatchEvent(new CustomEvent('yak:open-new-thread', { detail })), options);
        await expect(page.getByTestId('new-thread-dialog').getByTestId('start-thread-description')).toBeFocused();

        return async () => {
            const answered = page.waitForResponse((response) => new URL(response.url()).pathname === '/threads/new/form');
            answer();
            await answered;
            await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        };
    }

    test('another default repository is taken, and never kept as a pick of the person', async ({ yak, page }) => {
        const arrive = await openOnEarlierData(yak, page, { defaultRepo: 'acme/site' });
        await expect(repo(page)).toContainText('app');
        await page.getByTestId('start-thread-description').fill('Fix the footer');

        await arrive();
        await expect(repo(page)).toContainText('site');
        await expect(page.getByTestId('start-thread-description')).toHaveValue('Fix the footer');
        expect(await storedDraft(page)).toMatchObject({ description: 'Fix the footer', repo: null });
    });

    test('the repositories of the thread that was just started are taken', async ({ yak, page }) => {
        const arrive = await openOnEarlierData(yak, page, { lastPicks: { repo: 'acme/site', repositories: [], claudeAccountId: null } });

        await arrive();
        await expect(repo(page)).toContainText('site');
    });

    test('a pull request is picked once its repository is there', async ({ yak, page }) => {
        const { repos } = savedPage('new-thread/ready').props;
        yak.answer('GET', '/threads/new/existing-work', { json: { state: 'ready', data: null, pullRequests: [{ repo: 'acme/site', number: 12, title: 'Add a footer', branch: 'footer', isFork: false, thread: null }], branches: [] } });
        const arrive = await openOnEarlierData(yak, page, {}, { pullRequest: { repo: 'acme/site', number: 12 } }, { repos: repos.filter(({ slug }: { slug: string }) => slug !== 'acme/site') });
        await expect(page.getByTestId('work-link-problem')).toContainText('acme/site is not a repository in Yak.');

        await arrive();
        await expect(page.getByTestId('work-chip')).toContainText('#12 Add a footer');
        await expect(page.getByTestId('work-link-problem')).toHaveCount(0);
    });

    for (const [what, newer, earlier] of [
        ['newer last picks bring another repository', { lastPicks: { repo: 'acme/site', repositories: [{ repo: 'acme/api', role: 'changes' }], claudeAccountId: null } }, {}],
        ['only the default changes under last picks with another repository', { defaultRepo: 'acme/api' }, { lastPicks: { repo: 'acme/site', repositories: [{ repo: 'acme/api', role: 'changes' }], claudeAccountId: null } }],
    ] as const) {
        test(`the thread can start after ${what}`, async ({ yak, page }) => {
            yak.answer('GET', '/threads/new/repository-access', { json: { allowed: true, reason: null, state: 'ready' } });
            const arrive = await openOnEarlierData(yak, page, newer, {}, earlier);
            await page.getByTestId('start-thread-description').fill('Fix the footer');

            await arrive();
            await expect(page.getByTestId('repo-chip')).toHaveCount(2);
            await expect(page.getByTestId('start-thread-submit')).toBeEnabled();
        });
    }

    test('New thread over a form opened for a repository keeps that repository', async ({ yak, page }) => {
        const arrive = await openOnEarlierData(yak, page, {}, { repository: 'acme/site' });
        await arrive();
        await page.evaluate(() => window.dispatchEvent(new CustomEvent('yak:open-new-thread', { detail: {} })));
        await page.getByTestId('start-thread-description').fill('Fix the footer');

        await expect.poll(() => storedDraft(page)).toMatchObject({ description: 'Fix the footer' });
        await expect(repo(page)).toContainText('site');
        // The repository the dialog was opened for is no pick, so the next form does not start from it.
        expect(await storedDraft(page)).toMatchObject({ repo: null });
    });

    test('a repository picked before newer last picks arrive is still there on the next opening', async ({ yak, page }) => {
        const arrive = await openOnEarlierData(yak, page, { lastPicks: { repo: 'acme/site', repositories: [], claudeAccountId: null } });
        await repo(page).click();
        await page.getByTestId('repo-option').filter({ hasText: 'api' }).click();
        await arrive();
        await expect(repo(page)).toContainText('api');

        await page.keyboard.press('Escape');
        await expect(page.getByTestId('new-thread-dialog')).toHaveCount(0);
        await page.keyboard.press('Meta+Shift+o');
        await expect(repo(page)).toContainText('api');
    });

    test('a pick of the person stays, and is kept as one when it is the new default', async ({ yak, page }) => {
        const arrive = await openOnEarlierData(yak, page, { defaultRepo: 'acme/site' });
        await repo(page).click();
        await page.getByTestId('repo-option').filter({ hasText: 'site' }).click();
        await expect(repo(page)).toContainText('site');

        await arrive();
        await page.getByTestId('start-thread-description').fill('Fix the footer');
        await expect.poll(() => storedDraft(page)).toMatchObject({ description: 'Fix the footer', repo: 'acme/site' });
        await expect(repo(page)).toContainText('site');
    });

    test('a picked pull request stays when another default repository arrives', async ({ yak, page }) => {
        yak.answer('GET', '/threads/new/existing-work', { json: { state: 'ready', data: null, pullRequests: [{ repo: 'acme/app', number: 12, title: 'Add a footer', branch: 'footer', isFork: false, thread: null }], branches: [] } });
        const arrive = await openOnEarlierData(yak, page, { defaultRepo: 'acme/site' });
        await page.keyboard.insertText('Fix the checks of https://github.com/acme/app/pull/12');
        await expect(page.getByTestId('work-chip')).toContainText('#12 Add a footer');

        await arrive();
        await expect(repo(page)).toContainText('app');
        await expect(page.getByTestId('work-chip')).toContainText('#12 Add a footer');
    });

    test('a repository picked meanwhile stays when the one of the pull request arrives', async ({ yak, page }) => {
        const { repos } = savedPage('new-thread/ready').props;
        yak.answer('GET', '/threads/new/existing-work', { json: { state: 'ready', data: null, pullRequests: [{ repo: 'acme/site', number: 12, title: 'Add a footer', branch: 'footer', isFork: false, thread: null }], branches: [] } });
        const arrive = await openOnEarlierData(yak, page, {}, { pullRequest: { repo: 'acme/site', number: 12 } }, { repos: repos.filter(({ slug }: { slug: string }) => slug !== 'acme/site') });
        await repo(page).click();
        await page.getByTestId('repo-option').filter({ hasText: 'api' }).click();

        await arrive();
        await expect(repo(page)).toContainText('api');
        await expect(page.getByTestId('work-chip')).toHaveText('New branch');
        expect(yak.sentTo('GET', '/threads/new/existing-work').filter(({ query }) => query.number === '12')).toEqual([]);
    });
});

test('a desktop says when the form did not load, and Retry loads it', async ({ yak, page }) => {
    yak.answer('GET', '/threads/new/form', { status: 500, body: 'Server Error' });
    await yak.open('home/start', dialogData);
    await page.keyboard.press('Meta+Shift+o');
    const dialog = page.getByTestId('new-thread-dialog');
    await expect(dialog).toContainText('Could not load the form');

    yak.answer('GET', '/threads/new/form', () => {});
    await dialog.getByRole('button', { name: 'Retry' }).click();
    await expect(dialog.getByTestId('start-thread-description')).toBeVisible();
});

test('new thread stays a centred dialog on a desktop', async ({ yak, page }) => {
    await yak.open('home/start', dialogData);
    await page.keyboard.press('Meta+Shift+o');
    const dialog = page.getByTestId('new-thread-dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByTestId('new-thread-close')).toHaveCount(0);
    const box = await boxOf(dialog);
    expect(box.width).toBeLessThanOrEqual(660);
});

test.describe('on an unfolded iPhone Duo on its side', () => {
    test.use({ viewport: { width: 951, height: 669 }, isMobile: true, hasTouch: true });

    test('the dialog moves above the on-screen keyboard, and back when it closes', async ({ yak, page }) => {
        await yak.open('home/start', dialogData);
        await page.evaluate(() => window.dispatchEvent(new CustomEvent('yak:open-new-thread')));
        const dialog = page.getByTestId('new-thread-dialog');
        await expect(dialog.getByTestId('start-thread-description')).toBeFocused();
        const middle = async () => { const { y, height } = await boxOf(dialog); return Math.round(y + height / 2); };
        await expect.poll(middle).toBeCloseTo(334.5, -1);

        // The browser of the test has no keyboard, so the visible part of the page gets shorter by hand.
        const showKeyboard = (height: number) => page.evaluate((height) => {
            Object.defineProperty(window.visualViewport, 'height', { configurable: true, get: () => window.innerHeight - height });
            window.visualViewport?.dispatchEvent(new Event('resize'));
        }, height);
        await showKeyboard(300);
        await expect.poll(async () => { const { y, height } = await boxOf(dialog); return y >= 0 && y + height <= 369; }).toBe(true);
        await expect.poll(middle).toBeCloseTo(184.5, -1);

        // With little room the dialog scrolls, so its last row stays in reach.
        await showKeyboard(450);
        await expect.poll(async () => { const { y, height } = await boxOf(dialog); return y >= 0 && y + height <= 219; }).toBe(true);
        expect(await dialog.evaluate((element) => { element.scrollTop = element.scrollHeight; return element.scrollTop > 0; })).toBe(true);

        // iOS moves the page up to a field low in the dialog: here so far that the page ends at the keyboard.
        const move = (offset: number) => page.evaluate((offset) => {
            Object.defineProperty(window.visualViewport, 'offsetTop', { configurable: true, get: () => offset });
            window.visualViewport?.dispatchEvent(new Event('scroll'));
        }, offset);
        await showKeyboard(300);
        await move(300);
        await expect.poll(async () => { const { y, height } = await boxOf(dialog); return y >= 300 && y + height <= 669; }).toBe(true);
        await expect.poll(middle).toBeCloseTo(484.5, -1);

        await move(0);
        await showKeyboard(0);
        await expect.poll(middle).toBeCloseTo(334.5, -1);
    });
});
