import { expect, savedPage, test } from '../support/yak.ts';

const secretPath = '/repo/.env';

test.describe('a private thread of its owner', () => {
    test('says who can see it: only its owner, or the team', async ({ yak, page }) => {
        await yak.open('thread/cards/private-owner');

        await expect(page.getByRole('button', { name: 'Only you' })).toBeVisible();
        await expect(page.getByTestId('visibility-row-state')).toHaveText('Private');
        await expect(page.getByTestId('visibility-row-share')).toHaveText('Share');
        await expect(page.getByTestId('shared-people')).toHaveCount(0);

        await yak.open('thread/working');

        await expect(page.getByRole('button', { name: 'Team' })).toBeVisible();
    });

    test('says nothing to a teammate who cannot change who sees a team thread', async ({ yak, page }) => {
        await yak.open('thread/working', ({ thread }) => Object.assign(thread, { canShare: false }));

        await expect(page.getByTestId('thread-title')).toBeVisible();
        await expect(page.getByTestId('visibility-badge')).toHaveCount(0);
    });

    test('lists the people and the secret warning from the transcript in the share dialog', async ({ yak, page }) => {
        const saved = await yak.open('thread/cards/private-owner');
        const share = saved.answers!['/threads/thread01/share'];
        const owner = share.people.find((person: { role: string | null }) => person.role !== null);
        const teammate = share.people.find((person: { role: string | null }) => person.role === null);

        await page.getByTestId('visibility-badge').click();

        await expect(page.getByTestId('share-dialog')).toContainText('A thread started on your computer is private to you until you share it.');
        await expect(page.getByTestId('share-dialog')).toContainText('Anyone with a Yak account on this team can work in it like you.');
        await expect(page.getByTestId('share-dialog')).not.toContainText('can read it.');
        await expect(page.getByTestId('share-secret-warning')).toContainText(secretPath);
        await page.getByTestId('share-mode-people').check();
        await expect(page.getByTestId(`share-role-${owner.id}`)).toHaveText('Owner');
        await expect(page.getByTestId(`share-person-${teammate.id}`)).toBeVisible();
        await expect(page.getByTestId('share-people')).toContainText(teammate.name);
    });

    test('mentions API responses in the share dialog only when the thread has any', async ({ yak, page }) => {
        const saved = await yak.open('thread/cards/private-owner');
        await page.getByTestId('visibility-badge').click();
        await expect(page.getByTestId('share-dialog')).toBeVisible();
        await expect(page.getByTestId('share-api-responses')).toHaveCount(0);
        await page.keyboard.press('Escape');

        saved.answers!['/threads/thread01/share'].hasApiResponses = true;
        await page.getByTestId('visibility-badge').click();
        await expect(page.getByTestId('share-api-responses')).toContainText('This thread has API responses.');
    });

    test('shares with the people picked, and the badge and the sidebar say so', async ({ yak, page }) => {
        const saved = await yak.open('thread/cards/private-owner');
        const teammates = saved.answers!['/threads/thread01/share'].people.filter((person: { role: string | null }) => person.role === null);
        const list = structuredClone(yak.props.threadList);
        yak.answer('PUT', '/threads/thread01/share', () => {
            yak.props.thread.sharedWithCount = 2;
            list.threads[0].isShared = true;
            yak.answer('GET', '/threads/list', { json: list });
        });

        await page.getByTestId('visibility-badge').click();
        await page.getByTestId('share-mode-people').check();
        for (const teammate of teammates.slice(0, 2)) {
            await page.getByTestId(`share-person-${teammate.id}`).check();
        }
        await page.getByTestId('share-submit').click();

        expect((await yak.waitForSent('PUT', '/threads/thread01/share')).body).toEqual({ mode: 'people', user_ids: teammates.slice(0, 2).map((teammate: { id: number }) => teammate.id) });
        await expect(page.getByTestId('share-dialog')).toBeHidden();
        await expect(page.getByTestId('visibility-badge')).toHaveText('Shared with 2 people');
        await page.getByTestId('thread-title-thread01').hover();
        await expect(page.getByRole('tooltip')).toContainText('Shared with some people');
    });

    test('Everyone on the team turns the thread into a team thread', async ({ yak, page }) => {
        await yak.open('thread/cards/private-owner');
        yak.answer('PUT', '/threads/thread01/share', () => {
            yak.props.thread.visibility = 'team';
        });

        await page.getByTestId('visibility-badge').click();
        await page.getByTestId('share-mode-everyone').check();
        await page.getByTestId('share-submit').click();

        expect((await yak.waitForSent('PUT', '/threads/thread01/share')).body).toEqual({ mode: 'everyone', user_ids: [] });
        await expect(page.getByTestId('share-dialog')).toBeHidden();
        await expect(page.getByTestId('environment-visibility')).toContainText('Shared with the team');
    });

    test('shows the error of a failed save and stays with its owner', async ({ yak, page }) => {
        await yak.open('thread/cards/private-owner');
        yak.answer('PUT', '/threads/thread01/share', { status: 500, json: {} });

        await page.getByTestId('visibility-badge').click();
        await page.getByTestId('share-mode-everyone').check();
        await page.getByTestId('share-submit').click();

        await expect(page.getByTestId('share-error')).toContainText('This thread is still private');
        await expect(page.getByTestId('share-error')).toHaveAttribute('data-tone', 'fail');
        await expect(page.getByTestId('share-dialog')).toBeVisible();
        await expect(page.getByTestId('visibility-badge')).toHaveText('Only you');
    });

    test('lets the button work again after a failed save, and a second try is sent', async ({ yak, page }) => {
        await yak.open('thread/cards/private-owner');
        yak.answer('PUT', '/threads/thread01/share', { status: 500, json: {} });

        await page.getByTestId('visibility-badge').click();
        await page.getByTestId('share-mode-everyone').check();
        await page.getByTestId('share-submit').click();
        await expect(page.getByTestId('share-error')).toBeVisible();
        await expect(page.getByTestId('share-submit')).toBeEnabled();
        await page.getByTestId('share-submit').click();

        await expect.poll(() => yak.sentTo('PUT', '/threads/thread01/share').length).toBe(2);
    });

    test.describe('on a phone', () => {
        test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

        test('fits the share dialog and its button on the screen', async ({ yak, page }) => {
            await yak.open('thread/cards/private-owner');

            await page.getByTestId('thread-menu').click();
            await page.getByTestId('thread-menu-share').click();
            await page.getByTestId('share-mode-people').check();

            await expect(page.getByTestId('share-submit')).toBeVisible();
            await expect(page.getByTestId('share-dialog')).toBeInViewport({ ratio: 1 });
        });
    });
});

test.describe('a thread that is shared with people', () => {
    test('shows who it is shared with, and Remove narrows them down to Private', async ({ yak, page }) => {
        const saved = await yak.open('thread/cards/shared-with-people');
        const state = saved.answers!['/threads/thread01/share'];
        const [first, second] = state.userIds as number[];
        await expect(page.getByTestId('visibility-badge')).toHaveText('Shared with 2 people');
        await expect(page.getByTestId('visibility-row-state')).toHaveText('Shared with 2 people');

        const list = structuredClone(yak.props.threadList);
        yak.answer('PUT', '/threads/thread01/share', ({ body }) => {
            yak.props.thread.sharedWithCount = body.user_ids.length;
            list.threads[0].isShared = body.user_ids.length > 0;
            yak.answer('GET', '/threads/list', { json: list });
            state.mode = body.mode;
            state.userIds = body.user_ids;
        });
        await page.getByTestId(`share-remove-${first}`).click();

        expect((await yak.waitForSent('PUT', '/threads/thread01/share')).body).toEqual({ mode: 'people', user_ids: [second] });
        await expect(page.getByTestId('visibility-row-state')).toHaveText('Shared with 1 person');
        await expect(page.getByTestId(`share-remove-${first}`)).toHaveCount(0);

        await page.getByTestId(`share-remove-${second}`).click();

        await expect.poll(() => yak.sentTo('PUT', '/threads/thread01/share').at(-1)?.body).toEqual({ mode: 'only_me', user_ids: [] });
        await expect(page.getByTestId('visibility-row-state')).toHaveText('Private');
        await expect(page.getByTestId('shared-people')).toHaveCount(0);
    });

    test('a second Remove before the list is read again does not give the first person access back', async ({ yak, page }) => {
        const saved = await yak.open('thread/cards/shared-with-people');
        const state = saved.answers!['/threads/thread01/share'];
        const [first, second] = state.userIds as number[];
        await expect(page.getByTestId(`share-remove-${second}`)).toBeVisible();

        let release = () => {};
        const held = new Promise<void>((resolve) => (release = resolve));
        yak.answer('GET', '/threads/thread01/share', async () => {
            await held;
            return { json: state };
        });
        yak.answer('PUT', '/threads/thread01/share', ({ body }) => {
            yak.props.thread.sharedWithCount = body.user_ids.length;
            state.mode = body.mode;
            state.userIds = body.user_ids;
        });

        await page.getByTestId(`share-remove-${first}`).click();
        await page.getByTestId(`share-remove-${second}`).click();

        expect((await yak.waitForSent('PUT', '/threads/thread01/share', 2)).body).toEqual({ mode: 'only_me', user_ids: [] });
        release();
        await expect(page.getByTestId('visibility-row-state')).toHaveText('Private');
        await expect(page.getByTestId('shared-people')).toHaveCount(0);
    });

    test('tells a person it is shared with that it is, and offers them no sharing', async ({ yak, page }) => {
        await yak.open('thread/cards/shared-with-people', ({ thread }) => {
            // Only the owner hears how many people there are.
            Object.assign(thread, { isOwner: false, canShare: false, sharedWithCount: 0 });
        });

        await expect(page.getByTestId('visibility-badge')).toHaveText('Shared with you');
        await expect(page.getByRole('button', { name: 'Shared with you' })).toHaveCount(0);
    });
});

test.describe('a thread that does not open for the person', () => {
    /** The page after a request, as the server sends it: a Yak page with status 403. */
    const requestSent = (name: string) => {
        const saved = savedPage(name);

        return { status: 403, headers: { 'X-Inertia': 'true' }, json: { ...saved, props: { ...saved.props, request: 'pending' } } };
    };

    test('says the thread is private, and the request is sent and waits', async ({ yak, page }) => {
        await yak.open('thread/cards/unavailable-private');
        await expect(page.getByRole('heading', { name: 'This thread is private' })).toBeVisible();
        await expect(page.getByText('Add rate limit headers')).toHaveCount(0);
        yak.answer('POST', '/threads/thread01/access-request', requestSent('thread/cards/unavailable-private'));

        await page.getByTestId('request-access').click();

        await yak.waitForSent('POST', '/threads/thread01/access-request');
        await expect(page.getByRole('heading', { name: 'Request sent' })).toBeVisible();
    });

    test('a file in a private thread asks for the thread, says when the request fails, and then waits', async ({ yak, page }) => {
        await yak.open('thread/cards/unavailable-file');
        await expect(page.getByRole('heading', { name: 'This file is in a private thread' })).toBeVisible();
        yak.answer('POST', '/threads/thread01/access-request', { status: 500, body: 'error' });

        await page.getByTestId('request-access').click();

        await expect(page.getByTestId('request-access-failed')).toBeVisible();
        yak.answer('POST', '/threads/thread01/access-request', requestSent('thread/cards/unavailable-file'));

        await page.getByTestId('request-access').click();

        await expect(page.getByRole('heading', { name: 'Request sent' })).toBeVisible();
        await expect(page.getByText('This page opens the file when Priya says yes')).toBeVisible();
        await expect(page.getByTestId('request-access-failed')).toHaveCount(0);
    });

    test('a file that downloads is loaded once when access is given', async ({ yak, page }) => {
        await page.clock.install();
        await yak.open('thread/cards/unavailable-file', (props) => {
            Object.assign(props, { request: 'pending' });
        });
        await expect(page.getByRole('heading', { name: 'Request sent' })).toBeVisible();
        const { pathname, href } = new URL(page.url());
        let polls = 0;
        yak.answer('GET', pathname, (_sent, headers): { status?: number; body?: string; headers: Record<string, string> } => {
            if (headers['x-inertia'] !== 'true') {
                return { body: 'a,b', headers: { 'Content-Disposition': 'attachment; filename="export.csv"' } };
            }

            polls += 1;

            return { status: 409, headers: { 'X-Inertia-Location': href } };
        });

        const download = page.waitForEvent('download');
        await page.clock.runFor(10_000);
        await download;
        await page.clock.runFor(30_000);

        expect(polls).toBe(1);
    });

    test('says when any other page does not exist', async ({ yak, page }) => {
        await yak.open('thread/cards/unavailable-missing', (props) => {
            Object.assign(props, { subject: 'page' });
        });

        await expect(page.getByRole('heading', { name: 'Yak cannot find this page' })).toBeVisible();
        await expect(page.getByTestId('request-access')).toHaveCount(0);
    });

    test('says when a thread does not exist', async ({ yak, page }) => {
        await yak.open('thread/cards/unavailable-missing');

        await expect(page.getByRole('heading', { name: 'Yak cannot find this thread' })).toBeVisible();
    });
});
