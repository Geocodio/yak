import type { Locator, Page } from 'playwright/test';
import type { OpenPullRequest } from '@/types/existing-work';
import { expect, test, type SavedPage } from '../support/yak.ts';

const pullRequest = (number: number): OpenPullRequest => ({
    repo: 'acme/billing', number, title: `Shorten the invoice footer ${number}`, url: `https://github.com/acme/billing/pull/${number}`, branch: `footer-${number}`,
    isDraft: false, isMine: true, isFork: false, author: null, failedChecks: 0, thread: null,
});

const at = (clock: string) => (saved: SavedPage): void => {
    saved.savedAt = `${saved.savedAt.slice(0, 10)}T${clock}:00Z`;
};

/** Whether the nearest background behind the words covers the land. A box around the land itself lies behind it. */
const isOnSolid = (element: Element): boolean => {
    for (let box: Element | null = element; box !== null && box.querySelector('[data-testid="start-land"]') === null; box = box.parentElement) {
        const color = getComputedStyle(box).backgroundColor;
        if (!/^rgba\(.*, 0\)$/.test(color)) {
            return !/^rgba|\//.test(color);
        }
    }

    return false;
};

test.describe('home', () => {
    test('shows the splash and no checklist once a repository and an account exist', async ({ yak, page }) => {
        await yak.open('home/start');

        await expect(page.getByRole('heading', { level: 1, name: "Hi Jane, I'm Yak." })).toBeVisible();
        await expect(page.getByText('Point Yak at a problem.')).toHaveCount(0);
        await expect(page.getByTestId('start-screen')).toBeVisible();
        await expect(page.getByTestId('start-land')).toBeVisible();
        await expect(page.getByTestId('start-thread-form')).toBeVisible();
        await expect(page.getByTestId('welcome-checklist')).toHaveCount(0);
    });

    test('tells the iPhone app where the yak stands', async ({ yak, page }) => {
        await yak.open('home/start');

        const land = page.getByTestId('start-land');
        const [around, figure] = [(await land.boundingBox())!, (await land.locator('.land-yak').boundingBox())!];
        const told = async (name: string) => Number.parseFloat((await land.getAttribute(name)) ?? '');
        const scale = await told('data-scale');
        expect(scale).toBeGreaterThan(0);
        expect(Math.abs(around.x + (await told('data-summit-x')) - (figure.x + figure.width / 2))).toBeLessThan(1);
        expect(Math.abs(around.y + (await told('data-summit-y')) + 3 * scale - (figure.y + figure.height))).toBeLessThan(1);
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
        await expect(page.getByTestId('start-land')).toBeVisible();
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

    for (const [clock, light] of [['08:00', 'morning'], ['12:00', 'day'], ['18:00', 'evening'], ['23:00', 'night']]) {
        test(`the land has the light of ${clock}`, async ({ yak, page }) => {
            await yak.open('home/start', undefined, undefined, at(clock));

            await expect(page.getByTestId('start-land')).toHaveAttribute('data-time', light);
        });
    }

    test('the light changes on a page that stays open', async ({ yak, page }) => {
        await yak.open('home/start', undefined, undefined, at('16:59'));
        await expect(page.getByTestId('start-land')).toHaveAttribute('data-time', 'day');

        await page.clock.runFor('02:00');

        await expect(page.getByTestId('start-land')).toHaveAttribute('data-time', 'evening');
    });

    test('the land stands still, so an open page costs nothing', async ({ yak, page }) => {
        await yak.open('home/start');

        await expect(page.getByTestId('start-land')).not.toHaveAttribute('data-moving', 'true');
        const frames = await page.evaluate(() => {
            let count = 0;
            const request = window.requestAnimationFrame;
            window.requestAnimationFrame = (callback) => {
                count++;

                return request(callback);
            };

            return new Promise<number>((resolve) => setTimeout(() => resolve(count), 1000));
        });
        // Something else on the page may ask for a single frame; a land that moves asks for sixty.
        expect(frames).toBeLessThan(5);
    });

    test('a long list of pull requests stays readable over the land', async ({ yak, page }) => {
        await yak.open('home/start', (props) => {
            props.myPullRequests = { state: 'ready', data: [1, 2, 3, 4, 5].map(pullRequest), updatedAt: null, error: null };
        });

        const last = page.getByText('Shorten the invoice footer 5', { exact: true });
        await last.scrollIntoViewIfNeeded();
        await expect(last).toBeInViewport();
        const land = await page.getByTestId('start-land').boundingBox();
        expect(land!.y + land!.height).toBeLessThanOrEqual(page.viewportSize()!.height);
        // Nothing see-through lies between the words and the land.
        expect(await last.evaluate(isOnSolid)).toBe(true);
    });

    test('says over the land that GitHub did not answer, and how old the list is', async ({ yak, page }) => {
        const updatedAt = '2026-03-02T09:00:00Z';
        await yak.open('home/start', (props) => {
            props.myPullRequests = { state: 'unreachable', data: [pullRequest(1)], updatedAt, error: null };
        });
        expect(await page.getByTestId('my-pull-requests-stale').getByText('Could not reach GitHub.').evaluate(isOnSolid)).toBe(true);
    });

    test('keeps the age of the list readable over the land while it loads again', async ({ yak, page }) => {
        await yak.open('home/start', (props) => {
            props.myPullRequests = { state: 'refreshing', data: [pullRequest(1)], updatedAt: '2026-03-02T09:00:00Z', error: null };
        });

        await expect(page.getByTestId('my-pull-requests-refreshing')).not.toHaveCSS('text-shadow', 'none');
    });

    test('draws the land at the density of the screen that the window moved to', async ({ yak, page }) => {
        await yak.open('home/start', undefined, undefined, at('16:59'));
        const land = page.getByTestId('start-land');
        await expect(land).toHaveAttribute('data-time', 'day');

        await page.evaluate(() => Object.defineProperty(window, 'devicePixelRatio', { value: 2, configurable: true }));
        await page.clock.fastForward(61_000);

        await expect(land).toHaveAttribute('data-time', 'evening');
        await expect.poll(() => land.locator('canvas').first().evaluate((canvas: HTMLCanvasElement) => [canvas.width / canvas.clientWidth, canvas.getContext('2d')!.getTransform().a])).toEqual([2, 2]);
    });

    test('a low window keeps the composer free', async ({ yak, page }) => {
        await page.setViewportSize({ width: 800, height: 360 });
        await yak.open('home/start');

        const land = page.getByTestId('start-land');
        const [summit, scale] = [Number(await land.getAttribute('data-summit-y')), Number(await land.getAttribute('data-scale'))];
        expect(scale).toBeGreaterThan(0);
        expect(summit - 300 * scale).toBeGreaterThanOrEqual(0);
        await page.getByRole('textbox').first().fill('Shorten the invoice footer');
        await page.getByTestId('start-thread-form').getByRole('button', { name: /start/i }).last().click({ trial: true });
    });
});

test.describe('the secrets of the mountains', () => {
    const on = (moment: string) => (saved: SavedPage): void => {
        saved.savedAt = moment;
    };
    const clickOn = async (page: Page, target: Locator) => {
        const box = (await target.boundingBox())!;
        await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
    };

    /** One pull of the razor from the top of the head down over the hair; `x` goes from 0 at the left ear to 1. */
    const shave = async (page: Page, x: number) => {
        const box = (await page.locator('.land-yak').boundingBox())!;
        const at = box.x + box.width * (0.25 + 0.5 * x);
        await page.mouse.move(at, box.y + box.height * 0.18);
        await page.mouse.down();
        await page.mouse.move(at, box.y + box.height * 0.62, { steps: 6 });
        await page.mouse.up();
    };
    const bringClose = async (page: Page) => {
        const figure = page.locator('.land-yak');
        // Until the land has faded in, it is a layer of its own, and the yak in it cannot stand in front of the page.
        await expect.poll(() => page.getByTestId('start-land').evaluate((element) => element.getAnimations().length)).toBe(0);
        await clickOn(page, figure);
        await expect(figure).toHaveClass(/is-close/);
        await expect.poll(async () => Math.round((await figure.boundingBox())!.width)).toBe(172);
    };

    test('a razor shaves the yak where it is dragged, and the hair is back the next day', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await yak.open('home/start');
        const [figure, hair] = [page.locator('.land-yak'), page.getByTestId('land-yak-hair')];
        const small = (await figure.boundingBox())!.width;

        await bringClose(page);
        await clickOn(page, figure);
        await expect(figure, 'a click is no stroke').not.toHaveAttribute('data-shaved');
        await expect(page.getByTestId('land-razor')).toHaveCSS('opacity', '1');

        await shave(page, 0.1);
        const shaved = Number(await figure.getAttribute('data-shaved'));
        expect(shaved).toBeGreaterThan(10);
        expect(shaved).toBeLessThan(45);
        await expect(hair).toBeVisible();
        for (const x of [0.35, 0.62, 0.9]) {
            await shave(page, x);
        }
        await expect(hair).toBeHidden();
        await expect(page.getByTestId('land-yak-face')).toBeVisible();
        await expect(figure, 'it goes back to its summit').not.toHaveClass(/is-close/);
        await expect.poll(async () => (await figure.boundingBox())!.width).toBeLessThan(small * 1.2);
        // The pile of hair lies there and gets smaller with the yak; no pile at all is endlessly wide, so it fails too.
        await expect.poll(() => page.locator('.land-shavings').evaluate((canvas: HTMLCanvasElement) => {
            const { data } = canvas.getContext('2d')!.getImageData(0, 0, canvas.width, canvas.height);
            const columns = Array.from({ length: canvas.width * canvas.height }, (_, index) => index).filter((index) => data[index * 4 + 3] > 0).map((index) => index % canvas.width);

            return columns.length === 0 ? Infinity : (columns.reduce((most, column) => Math.max(most, column)) - columns.reduce((least, column) => Math.min(least, column))) / canvas.width * canvas.clientWidth;
        })).toBeLessThan(small * 1.6);

        await yak.open('home/start');
        await expect(hair).toBeHidden();
        await yak.open('home/start', undefined, undefined, on('2026-03-03T09:30:00Z'));
        await expect(hair).toBeVisible();
    });

    test.describe('with a finger', () => {
        test.use({ hasTouch: true });

        test('a tap brings the yak close and cuts nothing', async ({ yak, page }) => {
            await page.setViewportSize({ width: 1440, height: 900 });
            // The taller rows of a touch screen would stand over the yak.
            await yak.open('home/start', (props) => {
                props.myPullRequests = { state: 'ready', data: [], updatedAt: '2026-03-02T09:00:00Z', error: null };
            });
            const figure = page.locator('.land-yak');
            const box = (await figure.boundingBox())!;

            await page.touchscreen.tap(box.x + box.width / 2, box.y + box.height / 2);

            await expect(figure).toHaveClass(/is-close/);
            await expect(figure).not.toHaveAttribute('data-shaved');
        });
    });

    test('a half-shaved yak goes back to its summit on Escape, and when somebody goes on with the page', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await yak.open('home/start');
        const figure = page.locator('.land-yak');
        await bringClose(page);
        await shave(page, 0.1);

        await page.keyboard.press('Escape');
        await expect(figure).not.toHaveClass(/is-close/);
        await expect(page.getByTestId('land-yak-hair')).toBeVisible();
        await expect.poll(async () => (await figure.boundingBox())!.width).toBeLessThan(70);

        await bringClose(page);
        await page.getByTestId('start-thread-description').click();
        await expect(figure).not.toHaveClass(/is-close/);
        await expect(page.getByTestId('start-thread-description')).toBeFocused();
        await expect(figure).toHaveAttribute('data-shaved', /\d+/);
    });

    test('with reduced motion the razor cuts and nothing flies', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await yak.open('home/start');
        await bringClose(page);

        await shave(page, 0.1);

        await expect(page.locator('.land-yak')).toHaveAttribute('data-shaved', /\d+/);
        const isEmpty = await page.locator('.land-shavings').evaluate((canvas: HTMLCanvasElement) => !canvas.getContext('2d')!.getImageData(0, 0, canvas.width, canvas.height).data.some((value) => value > 0));
        expect(isEmpty).toBe(true);
    });

    test('the yak perks up under the pointer, and not under what stands over it', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await yak.open('home/start');
        const figure = page.locator('.land-yak');
        const box = (await figure.boundingBox())!;

        await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
        await expect(figure).toHaveAttribute('data-near', '');
        await page.getByTestId('start-thread-description').hover();
        await expect(figure).not.toHaveAttribute('data-near', '');
    });

    test('a click on what stands over the yak does not bring it close', async ({ yak, page }) => {
        await page.setViewportSize({ width: 800, height: 420 });
        await yak.open('home/start');
        const [form, figure] = [(await page.getByTestId('start-thread-form').boundingBox())!, (await page.locator('.land-yak').boundingBox())!];
        const point = { x: figure.x + figure.width / 2, y: figure.y + figure.height / 2 };
        expect(point.y).toBeGreaterThan(form.y);

        await page.mouse.click(point.x, point.y);

        await expect(page.locator('.land-yak')).not.toHaveClass(/is-close/);
    });

    test('a yeti walks by at night, waves when it is caught and ducks', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await yak.open('home/start', undefined, undefined, on('2026-03-02T23:06:00Z'));
        const yeti = page.getByTestId('land-yeti');
        await expect(yeti).toHaveAttribute('data-state', 'walking');
        const box = (await yeti.boundingBox())!;
        await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
        await expect(page.getByTestId('start-land').locator('..')).toHaveCSS('cursor', 'pointer');

        await clickOn(page, yeti);

        await expect(yeti).toHaveAttribute('data-state', 'waving');
        await expect(yeti).toHaveAttribute('data-state', 'hiding');
    });

    for (const { day, savedAt, flies } of [{ day: 'New Year', savedAt: '2027-01-01T12:00:00Z', flies: 1 }, { day: 'December', savedAt: '2026-12-09T12:00:00Z', flies: 1 }, { day: 'any other day', savedAt: '2026-03-09T12:00:00Z', flies: 0 }]) {
        test(`what flies over the land on ${day}`, async ({ yak, page }) => {
            await yak.open('home/start', undefined, undefined, on(savedAt));
            await page.clock.runFor(1000);

            await expect(page.getByTestId('land-particles')).toHaveCount(flies);
        });
    }

    test('with reduced motion nothing flies', async ({ yak, page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await yak.open('home/start', undefined, undefined, on('2027-01-01T12:00:00Z'));
        await page.clock.runFor(1000);

        await expect(page.getByTestId('land-particles')).toHaveCount(0);
    });

    test('the yak wears a hat on the day it was set up', async ({ yak, page }) => {
        await yak.open('home/start', (props) => (props.welcome.installedOn = '2024-03-02'));

        await expect(page.getByTestId('land-yak-hat')).toBeVisible();
    });
});
