import { expect, test } from '../support/yak.ts';

test.describe('home', () => {
    test('shows the splash and no checklist once a repository and an account exist', async ({ yak, page }) => {
        await yak.open('home/start');

        await expect(page.getByRole('heading', { name: 'Where to next?' })).toBeVisible();
        await expect(page.getByTestId('start-screen')).toBeVisible();
        await expect(page.getByTestId('contour-field')).toBeVisible();
        await expect(page.getByTestId('start-thread-form')).toBeVisible();
        await expect(page.getByTestId('welcome-checklist')).toHaveCount(0);
    });

    test('keeps the checklist and a locked start while setup is incomplete', async ({ yak, page }) => {
        await yak.open('home/checklist');

        await expect(page.getByTestId('welcome-checklist')).toBeVisible();
        await expect(page.getByTestId('welcome-start-locked')).toBeVisible();
        await expect(page.getByTestId('start-screen')).toHaveCount(0);
        await expect(page.getByTestId('new-thread-no-account')).toHaveCount(0);
        // The setup bar would repeat the checklist, so the welcome page leaves it out.
        await expect(page.getByTestId('setup-bar')).toHaveCount(0);
    });

    test('shows the splash on the full new thread page', async ({ yak, page }) => {
        await yak.open('threads/new');

        await expect(page.getByRole('heading', { name: 'Where to next?' })).toBeVisible();
        await expect(page.getByTestId('contour-field')).toBeVisible();
        await expect(page.getByText('Or start from an example')).toBeVisible();
    });

    test('the new thread page without an account shows the plain form', async ({ yak, page }) => {
        await yak.open('threads/new-not-ready');

        await expect(page.getByTestId('new-thread-page')).toBeVisible();
        await expect(page.getByTestId('start-screen')).toHaveCount(0);
    });
});

test.describe('the composer', () => {
    test('an example chip fills the composer and the thread starts with what is in it', async ({ yak, page }) => {
        await yak.open('home/start');
        yak.answer('POST', '/threads', () => {
            yak.props.flash.startedThreadId = 'thread01';
        });

        await page.getByRole('button', { name: 'Find out why docs search feels slow' }).click();
        await expect(page.getByTestId('start-thread-description')).toHaveValue('Find out why docs search feels slow');
        await expect(page.getByTestId('start-thread-submit')).toBeEnabled();
        await expect(page.getByText('Start research')).toBeVisible();

        await page.getByTestId('start-thread-submit').click();
        const sent = await yak.waitForSent('POST', '/threads');

        expect(sent.body).toMatchObject({ repo: 'acme/app', mode: 'research', description: 'Find out why docs search feels slow' });
    });

    test('starts with the reduced motion preference on', async ({ yak, page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await yak.open('home/start');
        yak.answer('POST', '/threads', () => {
            yak.props.flash.startedThreadId = 'thread01';
        });

        await page.getByTestId('start-thread-description').fill('Fix the flaky checkout test');
        await page.getByTestId('start-thread-submit').click();

        expect((await yak.waitForSent('POST', '/threads')).body).toMatchObject({ description: 'Fix the flaky checkout test' });
    });

    test('asks password managers to stay away', async ({ yak, page }) => {
        await yak.open('threads/new');

        const composer = page.getByTestId('start-thread-description');
        await expect(composer).toHaveAttribute('autocomplete', 'off');
        await expect(composer).toHaveAttribute('data-1p-ignore', /.*/);
    });

    for (const { name, slug, initial } of [
        { name: 'two segments', slug: 'acme/web', initial: 'A' },
        { name: 'a single segment', slug: 'solo', initial: 'S' },
    ]) {
        test(`the repository chip shows the owner initial for ${name}`, async ({ yak, page }) => {
            await yak.open('threads/new', (props) => {
                props.repos = [{ ...props.repos[0], slug, name: slug }];
                props.defaultRepo = slug;
            });

            await expect(page.getByTestId('start-thread-repo').getByTestId('repo-avatar')).toHaveText(initial);
        });
    }

    test.describe('on a phone', () => {
        test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

        test('keeps Start on the same row as the modes', async ({ yak, page }) => {
            await yak.open('home/start');

            const mode = (await page.getByTestId('start-mode-fix').boundingBox())!;
            const start = (await page.getByTestId('start-thread-submit').boundingBox())!;

            expect(start.y).toBeLessThan(mode.y + mode.height);
            expect(start.y + start.height).toBeGreaterThan(mode.y);
            expect(start.x + start.width).toBeLessThanOrEqual(390);
        });
    });
});
