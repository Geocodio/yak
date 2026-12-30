import { expect, test } from '../support/yak.ts';
import { answerPaletteSearch, openPalette, recordWindowOpenCalls } from './helpers.ts';

const palette = (page: import('playwright/test').Page) => page.getByTestId('app-palette');
const action = (page: import('playwright/test').Page, id: string) => page.getByTestId(`palette-action-${id}`);

test.describe('the palette on any page', () => {
    test('lists grouped actions with keycaps, and every destination', async ({ yak, page }) => {
        await yak.open('shell/palette');
        await openPalette(page);
        const dialog = page.getByRole('dialog');

        await expect(dialog).toContainText('Create');
        await expect(action(page, 'new-thread')).toContainText('New thread');
        await expect(action(page, 'new-thread')).toContainText('O');
        await expect(dialog).toContainText('Go to');
        await expect(action(page, 'go-repositories')).toContainText('Repositories');
        // The palette lists every destination, so Channels is reachable from any page.
        await expect(action(page, 'go-channels')).toBeVisible();
        await expect(action(page, 'next-needs-you')).toHaveCount(0);
    });

    test('each of create, new, start and spawn finds New thread', async ({ yak, page }) => {
        await yak.open('shell/palette');
        await openPalette(page);

        for (const word of ['create', 'new', 'start', 'spawn']) {
            await palette(page).fill(word);
            await expect(action(page, 'new-thread')).toBeVisible();
        }
    });

    test('new followed by text opens the dialog with that prompt', async ({ yak, page }) => {
        await yak.open('shell/palette', (props) => {
            props.newThread = { repos: props.repos, picker: props.picker, defaultRepo: props.defaultRepo, lastPicks: null };
        });
        await openPalette(page);

        await palette(page).fill('new fix the login bug');
        await page.keyboard.press('Enter');

        await expect(page.getByTestId('new-thread-dialog').getByTestId('start-thread-description')).toHaveValue('fix the login bug');
    });

    test('an action that cannot run is hidden when empty and disabled with its reason when typed', async ({ yak, page }) => {
        await yak.open('shell/palette');
        await openPalette(page);
        await expect(action(page, 'new-thread')).toBeVisible();
        await expect(action(page, 'next-needs-you')).toHaveCount(0);

        await palette(page).fill('next');
        await expect(action(page, 'next-needs-you')).toContainText('Nothing needs you');
        await expect(action(page, 'next-needs-you')).toHaveAttribute('aria-disabled', 'true');
    });

    test('Escape closes the palette and the query is gone when it opens again', async ({ yak, page }) => {
        await yak.open('shell/palette');
        await openPalette(page);

        await palette(page).fill('repo');
        await page.keyboard.press('Escape');
        await expect(palette(page)).toHaveCount(0);
        await openPalette(page);

        await expect(palette(page)).toHaveValue('');
    });

    for (const { name, picks, first } of [
        { name: 'without a pick, PR reviews come first', picks: [], first: 'go-pr-reviews' },
        { name: 'an action that was picked before ranks first among equal matches', picks: [['go-prompts', 1]], first: 'go-prompts' },
    ]) {
        test(name, async ({ yak, page }) => {
            await page.addInitScript((stored) => localStorage.setItem('yak:palette:picks', JSON.stringify(stored)), picks);
            await yak.open('shell/palette');
            await openPalette(page);

            await palette(page).fill('p');

            await expect(action(page, 'go-prompts')).toBeVisible();
            const rows = await page.getByTestId(/^palette-action-go-/).evaluateAll((elements) => elements.map((element) => element.getAttribute('data-testid')));
            const goTo = [first === 'go-prompts' ? 'palette-action-go-prompts' : 'palette-action-go-pr-reviews', first === 'go-prompts' ? 'palette-action-go-pr-reviews' : 'palette-action-go-prompts'];
            expect(rows.indexOf(goTo[0])).toBeLessThan(rows.indexOf(goTo[1]));
        });
    }

    test('running an action remembers the pick', async ({ yak, page }) => {
        await yak.open('shell/palette');
        await openPalette(page);

        await palette(page).fill('keyboard');
        await action(page, 'show-shortcuts').click();

        await expect(page.getByTestId('shortcuts-dialog')).toBeVisible();
        expect(await page.evaluate(() => localStorage.getItem('yak:palette:picks'))).toContain('show-shortcuts');
    });
});

test.describe('search results', () => {
    test('a thread title lists it under Threads, and a closed thread says so', async ({ yak, page }) => {
        await yak.open('shell/palette');
        answerPaletteSearch(yak);
        await openPalette(page);

        await palette(page).fill('invoice');
        await expect(page.getByRole('dialog')).toContainText('Threads');
        await expect(action(page, 'thread:invoice1')).toContainText('Rework invoice export');

        await palette(page).fill('legacy');
        await expect(action(page, 'thread:legacy01')).toContainText('Closed');
        await expect(action(page, 'thread:legacy01')).toContainText('acme/app');
    });

    test('a thread that waits for the person says why, with its pull request', async ({ yak, page }) => {
        await yak.open('shell/palette');
        const answer = structuredClone(yak.answers['/palette/search?query=importer']);
        Object.assign(answer.threads[0].listRow, { viewerState: 'needs_you', needsYouReason: 'question', needsYouLabel: 'Asked you a question', needsYouDetail: 'Which files may go?', stateLine: 'Asked you a question' });
        yak.answer('GET', '/palette/search', () => ({ json: answer }));
        await openPalette(page);

        await palette(page).fill('importer');

        const row = action(page, 'thread:importer');
        await expect(row.getByRole('img', { name: 'Needs you' })).toBeVisible();
        await expect(row).toContainText('Which files may go?');
        await expect(row).toContainText('#12');
    });

    test('the search says that it runs, and that it failed, instead of No matches', async ({ yak, page }) => {
        await yak.open('shell/palette');
        let fail: () => void = () => {};
        const held = new Promise<void>((resolve) => (fail = resolve));
        yak.answer('GET', '/palette/search', async () => {
            await held;

            return { status: 422, json: {} };
        });
        await openPalette(page);

        await palette(page).fill('zebra');
        await expect(page.getByRole('dialog').getByRole('status')).toHaveText('Searching');
        // It stands last: a row that moves under a still pointer gets selected, and Enter would run it.
        await expect(page.getByTestId(/^palette-(?!ask-footer)/).last()).toHaveAttribute('data-disabled', 'true');
        fail();

        await expect(page.getByRole('dialog').getByRole('alert')).toContainText('The search did not answer.');
        await expect(page.getByRole('dialog').getByRole('status')).toHaveCount(0);
    });

    test('a text too long for the search is not looked up', async ({ yak, page }) => {
        await yak.open('shell/palette');
        await openPalette(page);

        await palette(page).fill('why '.repeat(30));
        await page.clock.fastForward(1000);

        await expect(page.getByRole('dialog').getByRole('status')).toHaveCount(0);
        expect(yak.sentTo('GET', '/palette/search')).toHaveLength(0);
    });

    test('docs stand last with the text that matched, and open in a new window', async ({ yak, page }) => {
        await yak.open('shell/palette');
        answerPaletteSearch(yak);
        const opened = await recordWindowOpenCalls(page);
        await openPalette(page);

        await palette(page).fill('usage limit');

        const row = page.getByTestId(/^palette-action-doc:/).first();
        await expect(row).toContainText('Troubleshooting › Usage limit');
        await expect(row.locator('mark')).toHaveText(['Usage', 'limit']);
        await expect(page.getByRole('dialog')).toContainText('Docs');
        await expect(page.getByTestId(/^palette-(?!ask-footer)/).last()).toContainText('Claude accounts › Usage limits');
        // A link, so that Cmd-click works as everywhere.
        const url = 'https://geocodio.github.io/yak/docs/troubleshooting/#usage-limit';
        await expect(row).toHaveAttribute('href', url);

        await row.click();

        expect(await opened()).toEqual([[url, '_blank', 'noopener']]);
        await expect(palette(page)).toHaveCount(0);
    });

    test('Tab on a result lists its actions with the input focused, and Backspace returns to the results', async ({ yak, page }) => {
        await yak.open('shell/palette');
        answerPaletteSearch(yak);
        await openPalette(page);
        await palette(page).fill('invoice');
        await expect(action(page, 'thread:invoice1')).toBeVisible();

        await page.keyboard.press('Tab');

        await expect(page.getByTestId('palette-step')).toBeVisible();
        await expect(palette(page)).toBeFocused();
        await expect(action(page, 'thread-open')).toBeVisible();
        await expect(action(page, 'thread-copy-link')).toBeVisible();
        await expect(action(page, 'thread-open-preview')).toContainText('This thread has no preview yet');

        // A key typed in the step goes into the input, filters the step and runs no hotkey.
        await page.keyboard.type('copy');
        await expect(action(page, 'thread-copy-link')).toBeVisible();
        await expect(action(page, 'thread-open')).toHaveCount(0);
        await expect(palette(page)).toHaveValue('copy');

        await palette(page).fill('');
        await page.keyboard.press('Backspace');

        await expect(page.getByTestId('palette-step')).toHaveCount(0);
        await expect(palette(page)).toBeFocused();
        await expect(palette(page)).toHaveValue('invoice');
        await expect(action(page, 'thread:invoice1')).toBeVisible();
    });

    test('Escape in a step returns to the root list with the input focused', async ({ yak, page }) => {
        await yak.open('shell/palette');
        answerPaletteSearch(yak);
        await openPalette(page);
        await palette(page).fill('invoice');
        await expect(action(page, 'thread:invoice1')).toBeVisible();
        await page.keyboard.press('Tab');
        await expect(page.getByTestId('palette-step')).toBeVisible();

        await page.keyboard.press('Escape');

        await expect(page.getByTestId('palette-step')).toHaveCount(0);
        await expect(palette(page)).toBeVisible();
        await expect(palette(page)).toBeFocused();
    });

    for (const [person, isAdmin] of [['an admin', true], ['a member', false]] as const) {
        test(`the settings pages for admins are ${isAdmin ? 'there' : 'left out'} for ${person}`, async ({ yak, page }) => {
            await yak.open('shell/repositories', (props) => {
                (props.auth as { user: { isAdmin: boolean } }).user.isAdmin = isAdmin;
            });
            await openPalette(page);

            for (const [query, slug] of [['people', 'people'], ['capacity', 'limits'], ['review rules', 'pr-review']]) {
                await palette(page).fill('claude accounts');
                await expect(action(page, 'settings-claude-accounts')).toBeVisible();
                await palette(page).fill(query);
                await expect(action(page, 'settings-claude-accounts')).toHaveCount(0);
                await expect(action(page, `settings-${slug}`)).toHaveCount(isAdmin ? 1 : 0);
            }
        });
    }

    test('a repository result offers a new thread in it', async ({ yak, page }) => {
        await yak.open('shell/palette', (props) => {
            props.newThread = { repos: props.repos, picker: props.picker, defaultRepo: props.defaultRepo, lastPicks: null };
        });
        answerPaletteSearch(yak);
        await openPalette(page);

        await palette(page).fill('website');
        await expect(action(page, 'repository:acme/site')).toBeVisible();
        await page.keyboard.press('Tab');
        await expect(action(page, 'repository-new-thread')).toContainText('New thread in this repository');
        await page.keyboard.press('Enter');

        await expect(page.getByTestId('new-thread-dialog')).toBeVisible();
    });

    test('Enter on a pull request result opens GitHub in a new window', async ({ yak, page }) => {
        await yak.open('shell/palette');
        answerPaletteSearch(yak);
        const opened = await recordWindowOpenCalls(page);
        await openPalette(page);

        await palette(page).fill('importer');
        await expect(action(page, 'pull-request:acme/app#12')).toBeVisible();
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Enter');

        await expect(palette(page)).toHaveCount(0);
        expect((await opened()).at(-1)).toEqual(['https://github.com/acme/app/pull/12', '_blank', 'noopener']);
    });

    test('a pull request number with no thread shows the pull request once GitHub answers, and Enter starts a thread on it', async ({ yak, page }) => {
        await yak.open('shell/palette', (props) => {
            props.newThread = { repos: props.repos, picker: props.picker, defaultRepo: props.defaultRepo, lastPicks: null };
        });
        const pullRequest = { number: 695, title: 'Fix the leave guard', repo: 'acme/app', url: 'https://github.com/acme/app/pull/695', isDraft: false };
        let isReady = false;
        yak.answer('GET', '/palette/search', () => ({
            json: { threads: [], repositories: [], pullRequests: [], gitHubPullRequests: isReady ? { state: 'ready', pullRequests: [pullRequest] } : { state: 'loading', pullRequests: [] } },
        }));
        await openPalette(page);

        await palette(page).fill('695');
        await yak.waitForSent('GET', '/palette/search');
        isReady = true;
        await page.clock.fastForward(1000);

        await expect(action(page, 'github-pull-request:acme/app#695')).toContainText('acme/app #695 · no thread');
        await page.keyboard.press('Enter');

        await expect(page.getByTestId('new-thread-dialog')).toBeVisible();
    });

    test('results from an earlier query do not replace the current ones', async ({ yak, page }) => {
        await yak.open('shell/palette');
        // The answer for "alpha" is held until the test lets it go, and arrives after the answer for "beta".
        let letAlphaGo: () => void = () => {};
        const alphaHeld = new Promise<void>((resolve) => (letAlphaGo = resolve));
        yak.answer('GET', '/palette/search', async ({ query }) => {
            if (query.query === 'alpha') {
                await alphaHeld;
            }

            return { json: yak.answers[`/palette/search?query=${query.query}`] };
        });
        await openPalette(page);

        await palette(page).fill('alpha');
        await yak.waitForSent('GET', '/palette/search');
        await palette(page).fill('beta');
        await expect(action(page, 'thread:beta0001')).toBeVisible();

        letAlphaGo();
        await expect.poll(() => yak.sentTo('GET', '/palette/search').length).toBe(2);
        await page.clock.fastForward(1000);

        await expect(action(page, 'thread:beta0001')).toBeVisible();
        await expect(action(page, 'thread:alpha001')).toHaveCount(0);
    });

    test('a search answer that lands after the palette closed does not show on reopen', async ({ yak, page }) => {
        await yak.open('shell/palette');
        let letGammaGo: () => void = () => {};
        const gammaHeld = new Promise<void>((resolve) => (letGammaGo = resolve));
        yak.answer('GET', '/palette/search', async ({ query }) => {
            await gammaHeld;

            return { json: yak.answers[`/palette/search?query=${query.query}`] };
        });
        await openPalette(page);

        await palette(page).fill('gamma');
        await yak.waitForSent('GET', '/palette/search');
        await page.keyboard.press('Escape');
        await expect(palette(page)).toHaveCount(0);
        letGammaGo();
        await page.clock.fastForward(1000);
        await openPalette(page);

        await expect(palette(page)).toHaveValue('');
        await expect(action(page, 'thread:gamma001')).toHaveCount(0);
    });
});

test.describe('keys', () => {
    test('an open palette blocks plain-key hotkeys even when focus is outside the input', async ({ yak, page }) => {
        await yak.open('shell/palette');
        await openPalette(page);

        await page.evaluate(() => {
            const popup = document.querySelector<HTMLElement>('[data-command-palette]')!;
            popup.setAttribute('tabindex', '-1');
            popup.focus();
        });
        await page.keyboard.press('?');
        await page.clock.fastForward(1000);

        await expect(palette(page)).toBeVisible();
        await expect(page.getByTestId('shortcuts-dialog')).toHaveCount(0);
    });
});
