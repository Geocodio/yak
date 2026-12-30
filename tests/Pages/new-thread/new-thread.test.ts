import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

const placeholder = 'What should Yak do?';
const description = (page: Page) => page.getByTestId('start-thread-description');

test.describe('ready to start', () => {
    test('shows the start controls and no tips under the composer', async ({ yak, page }) => {
        await yak.open('new-thread/ready');

        await expect(description(page)).toHaveAttribute('placeholder', placeholder);
        await expect(page.getByText('What should Yak work on?')).toHaveCount(0);
        await expect(page.getByText('Start change')).toBeVisible();
        await expect(page.getByText('Start thread', { exact: true })).toHaveCount(0);
        await expect(page.getByText('How accounts work')).toBeVisible();
        for (const tip of ['Yak makes the change and opens a pull request for you to review.', 'Type @ to pick a repo.', 'Paste or drop screenshots and files.']) {
            await expect(page.getByText(tip)).toHaveCount(0);
        }
        await expect(page.getByTestId('start-thread-footer')).toHaveCount(0);
        for (const blocked of ['new-thread-repo-setting-up', 'new-thread-no-repository', 'new-thread-no-account']) {
            await expect(page.getByTestId(blocked)).toHaveCount(0);
        }

        await page.getByTestId('start-mode-research').click();

        await expect(page.getByText('Start research')).toBeVisible();
        await expect(page.getByTestId('start-thread-form')).toContainText('⌘');
    });

    test('shows Pick a repo and a disabled button when no repo is chosen', async ({ yak, page }) => {
        await yak.open('new-thread/ready', (props) => {
            props.defaultRepo = null;
        });

        await expect(page.getByText('Pick a repo')).toBeVisible();
        await expect(description(page)).toHaveAttribute('placeholder', placeholder);
        await expect(page.getByTestId('start-thread-submit')).toBeDisabled();
    });

    for (const chord of ['Meta+Enter', 'Control+Enter']) {
        test(`submits with ${chord}`, async ({ yak, page }) => {
            await yak.open('new-thread/ready');
            yak.answer('POST', '/threads', () => {});

            await description(page).fill('Fix the flaky checkout test');
            await description(page).press(chord);

            const sent = await yak.waitForSent('POST', '/threads');
            expect(sent.body).toMatchObject({ repo: 'acme/app', mode: 'fix', description: 'Fix the flaky checkout test' });
        });
    }

    test('starts the visibility switch on the default and sends the pick', async ({ yak, page }) => {
        await yak.open('new-thread/ready', (props) => {
            props.defaultVisibility = 'private';
        });
        yak.answer('POST', '/threads', () => {});

        await expect(page.getByTestId('start-visibility-private')).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByTestId('start-private-note')).toHaveCount(0);

        await page.getByTestId('start-visibility-team').click();

        await description(page).fill('Try another cache');
        await page.getByTestId('start-thread-submit').click();
        expect((await yak.waitForSent('POST', '/threads')).body).toMatchObject({ visibility: 'team' });
    });

    test('keeps the prompt, repos and mode in the browser and clears them once the thread starts', async ({ yak, page }) => {
        const stored = () => page.evaluate(() => localStorage.getItem('yak.newThreadDraft'));
        yak.answer('GET', '/threads/new/repository-access', () => ({ json: { allowed: true, reason: null } }));
        await yak.open('new-thread/ready');
        await description(page).fill('Fix the flaky checkout test');
        await page.getByRole('button', { name: 'Primary repository' }).click();
        await page.getByRole('option', { name: 'acme/site' }).click();
        // The primary picker plays a closing animation; its options must be gone before the add-repo picker lists the same names.
        await expect(page.getByRole('option')).toHaveCount(0);
        await page.getByTestId('add-repo').click();
        await page.getByRole('option', { name: 'acme/api' }).click();
        await page.getByTestId('start-mode-research').click();
        await expect.poll(async () => JSON.parse((await stored()) ?? '{}')).toMatchObject({ description: 'Fix the flaky checkout test', repo: 'acme/site', mode: 'research', repositories: [{ repo: 'acme/api', role: 'changes' }] });

        await page.reload();
        await expect(description(page)).toHaveValue('Fix the flaky checkout test');
        await expect(page.getByTestId('start-thread-repo')).toContainText('site');
        await expect(page.getByTestId('repo-chip')).toHaveCount(2);
        await expect(page.getByTestId('start-mode-research')).toHaveAttribute('aria-pressed', 'true');

        yak.answer('POST', '/threads', () => {});
        await description(page).press('Meta+Enter');
        expect((await yak.waitForSent('POST', '/threads')).body).toMatchObject({ repo: 'acme/site', mode: 'research', repositories: [{ repo: 'acme/api', role: 'changes' }] });
        await expect.poll(stored).toBeNull();
    });

    /** What the browser sees when Yak was updated: the page the start leads to answers 409, and Inertia loads it whole. */
    const updatedAnswer = (path: string) => ({ status: 409, headers: { 'x-inertia-location': `http://yak.test${path}`, 'x-inertia-version': 'new-version' } });
    const storedPrompt = (page: Page) => page.evaluate(() => JSON.parse(localStorage.getItem('yak.newThreadDraft') ?? '{}').description);

    test('clears the prompt when Yak was updated and the new thread loads as a whole page', async ({ yak, page }) => {
        await yak.open('new-thread/ready');
        yak.serve('thread/cards/ready-for-pull-request');
        yak.answer('POST', '/threads', updatedAnswer('/threads/thread01'));
        await description(page).fill('Fix the flaky checkout test');
        await expect.poll(() => storedPrompt(page)).toBe('Fix the flaky checkout test');

        await page.getByTestId('start-thread-submit').click();
        await page.waitForURL('**/threads/thread01');
        expect(await storedPrompt(page)).toBeUndefined();
    });

    test('keeps the prompt when Yak was updated and the start leads to no thread', async ({ yak, page }) => {
        const saved = await yak.open('new-thread/ready');
        yak.answer('POST', '/threads', updatedAnswer(saved.url));
        await description(page).fill('Fix the flaky checkout test');

        const reloaded = page.waitForEvent('load');
        await page.getByTestId('start-thread-submit').click();
        await reloaded;
        await expect(description(page)).toHaveValue('Fix the flaky checkout test');
    });

    test('restores a prompt the earlier version saved, and ignores a stored repo that is gone', async ({ yak, page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('yak.newThreadPrompt', 'Old prompt');
        });
        await yak.open('new-thread/ready');
        await expect(description(page)).toHaveValue('Old prompt');

        await page.evaluate(() => localStorage.setItem('yak.newThreadDraft', JSON.stringify({ description: 'Hi there', repo: 'acme/gone' })));
        await page.reload();
        await expect(description(page)).toHaveValue('Hi there');
        await expect(page.getByTestId('start-thread-repo')).toContainText('app');
    });

    test('checks a restored extra repo again and blocks the start when Yak lost access to it', async ({ yak, page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('yak.newThreadDraft', JSON.stringify({ description: 'Fix the cart', repo: 'acme/site', repositories: [{ repo: 'acme/api', role: 'changes' }] }));
        });
        yak.answer('GET', '/threads/new/repository-access', () => ({ json: { allowed: false, reason: 'The GitHub app is not installed there.' } }));
        await yak.open('new-thread/ready');

        await expect(page.getByTestId('repo-chip')).toHaveCount(2);
        await expect(page.getByTestId('repo-error')).toContainText('Yak cannot reach acme/api.');
        await expect(page.getByTestId('start-thread-submit')).toBeDisabled();
        await expect.poll(() => page.evaluate(() => JSON.parse(localStorage.getItem('yak.newThreadDraft') ?? '{}').repositories)).toEqual([]);
    });

    test('finds a repo by typing, best match first, and picks it with Enter', async ({ yak, page }) => {
        await yak.open('new-thread/ready', (props) => {
            props.repos = ['geocodio/api', 'geocodio/geocodio-docs', 'geocodio/geocodio', 'geocodio/yak'].map((slug) => ({ ...props.repos[0], slug, name: slug.split('/')[1] }));
            props.defaultRepo = 'geocodio/api';
        });
        await page.getByRole('button', { name: 'Primary repository' }).click();
        await page.getByTestId('repo-search').fill('geocodio');

        await expect(page.getByTestId('repo-option')).toHaveText(['geocodio/geocodio', 'geocodio/geocodio-docs', 'geocodio/api', 'geocodio/yak']);
        await page.getByTestId('repo-search').press('Enter');
        await expect(page.getByTestId('repo-search-menu')).toHaveCount(0);
        await expect(page.getByTestId('repo-chip-name')).toHaveText('geocodio/geocodio');

        await page.getByRole('button', { name: 'Primary repository' }).click();
        await page.getByTestId('repo-search').fill('zzz');
        await expect(page.getByTestId('repo-search-menu')).toContainText('No matching repo');
    });

    test('opens a repository picker when @ is typed and applies the pick', async ({ yak, page }) => {
        await yak.open('new-thread/ready');
        await expect(page.getByTestId('start-thread-repo')).toContainText('app');

        await description(page).fill('Fix the cart @');
        await expect(page.getByTestId('at-repo-menu')).toContainText('acme/site');

        await description(page).fill('Fix the cart @sit');
        await page.getByTestId('at-repo-option').click();

        await expect(page.getByTestId('at-repo-menu')).toHaveCount(0);
        await expect(page.getByTestId('start-thread-repo')).toContainText('site');
        await expect(description(page)).toHaveValue('Fix the cart @acme/site ');
        await expect(page.getByTestId('repo-mention')).toHaveText('@acme/site');

        await description(page).press('Backspace');
        await description(page).press('Backspace');

        await expect(description(page)).toHaveValue('Fix the cart ');
        await expect(page.getByTestId('repo-mention')).toHaveCount(0);
    });

    test('makes the first @ pick the primary repository and adds later picks next to it', async ({ yak, page }) => {
        yak.answer('GET', '/threads/new/repository-access', { json: { allowed: true, reason: null, state: 'ready' } });
        await yak.open('new-thread/ready');

        await description(page).fill('Move @sit');
        await page.getByTestId('at-repo-option').click();
        await expect(page.getByTestId('start-thread-repo')).toContainText('site');
        await description(page).pressSequentially('into @app');
        await page.getByTestId('at-repo-option').click();

        await expect(description(page)).toHaveValue('Move @acme/site into @acme/app ');
        await expect(page.getByTestId('repo-mention')).toHaveCount(2);
        await expect(page.getByTestId('start-thread-repo')).toContainText('site');
        await expect(page.getByTestId('repo-chip')).toHaveCount(2);
    });

    test('removes an extra repository from the extras when it becomes the primary one', async ({ yak, page }) => {
        yak.answer('GET', '/threads/new/repository-access', { json: { allowed: true, reason: null, state: 'ready' } });
        await yak.open('new-thread/ready');
        yak.answer('POST', '/threads', () => {});
        await description(page).fill('Move @sit');
        await page.getByTestId('at-repo-option').click();
        await description(page).pressSequentially('into @app');
        await page.getByTestId('at-repo-option').click();
        await expect(page.getByTestId('repo-chip')).toHaveCount(2);
        await expect(page.getByTestId('start-thread-repo')).toContainText('site');

        await page.getByRole('button', { name: 'Primary repository' }).click();
        await page.getByRole('option', { name: 'acme/app' }).click();

        await expect(page.getByTestId('start-thread-repo')).toContainText('app');
        await expect(page.getByTestId('repo-chip')).toHaveCount(1);
        await page.getByTestId('start-thread-submit').click();

        const sent = await yak.waitForSent('POST', '/threads');
        expect(sent.body.repo).toBe('acme/app');
        expect(sent.body.repositories ?? []).toEqual([]);
    });

    test('keeps a selection made right after an @ pick, so replacing the text does not double it', async ({ yak, page }) => {
        await yak.open('new-thread/ready');
        await description(page).fill('Move @sit');

        // The steps of a paste over the whole text, or of Playwright's fill: pick, let React commit, select all, wait a frame, type over it.
        await page.evaluate(async () => {
            const field = document.querySelector<HTMLTextAreaElement>('[data-testid="start-thread-description"]')!;
            document.querySelector('[data-testid="at-repo-option"]')!.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }));
            await new Promise((resolve) => setTimeout(resolve, 0));
            field.focus();
            field.setSelectionRange(0, field.value.length);
            await new Promise((resolve) => requestAnimationFrame(resolve));
            document.execCommand('insertText', false, field.value + 'into it');
        });

        await expect(description(page)).toHaveValue('Move @acme/site into it');
    });

    test('opens a pasted screenshot from its draft tile in the lightbox', async ({ yak, page }) => {
        await yak.open('new-thread/ready');

        await page.evaluate(() => {
            const png = Uint8Array.from(atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='), (character) => character.charCodeAt(0));
            const transfer = new DataTransfer();
            transfer.items.add(new File([png], 'chart.png', { type: 'image/png' }));
            document.querySelector('[data-testid="start-thread-description"]')!.dispatchEvent(new ClipboardEvent('paste', { clipboardData: transfer, bubbles: true, cancelable: true }));
        });
        await page.locator('[data-testid="draft-attachment"] button[aria-label^="View"]').click();
        await expect(page.getByTestId('media-lightbox')).toBeVisible();

        await page.keyboard.press('Escape');

        await expect(page.getByTestId('media-lightbox')).toHaveCount(0);
    });

    test('shows the start-failed banner when the start is rejected', async ({ yak, page }) => {
        await yak.open('new-thread/ready');
        yak.answer('POST', '/threads', () => {
            yak.props.errors = { repo: 'Setup failed for acme/app. Open the repository and re-run setup first.' };
        });

        await description(page).fill('Fix the flaky checkout test');
        await page.getByTestId('start-thread-submit').click();

        await expect(page.getByTestId('start-thread-error')).toContainText('Yak could not start the task.');
        await expect(page.getByTestId('start-thread-error')).toContainText('Setup failed for acme/app');
    });
});

test('falls back to the shared account when the person has none of their own', async ({ yak, page }) => {
    await yak.open('new-thread/shared-account');
    yak.answer('POST', '/threads', () => {});

    await expect(page.getByText('You have no Claude account yet, so this task runs on the shared account Yak Acme.')).toBeVisible();
    await expect(page.getByText('Add your own')).toBeVisible();
    await expect(page.getByTestId('new-thread-no-account')).toHaveCount(0);

    await description(page).fill('Fix the flaky checkout test');
    await expect(page.getByTestId('start-thread-submit')).toBeEnabled();
    await page.getByTestId('start-thread-submit').click();

    await yak.waitForSent('POST', '/threads');
});

test.describe('the usage in the account menu', () => {
    const RESETS_LATER = '2099-01-01T00:00:00Z';
    const used = (percent: number, resetsAt = RESETS_LATER) => ({ percent, resetsAt });
    const openMenu = async (page: Page) => {
        await page.getByRole('button', { name: 'Claude account' }).click();
        await expect(page.getByTestId('account-picker-menu')).toBeVisible();
    };
    const row = (page: Page, name: string) => page.getByRole('menuitemcheckbox', { name, exact: true });

    test('shows what each account has used of the limits it has', async ({ yak, page }) => {
        await yak.open('new-thread/ready', (props) => {
            const [main, spare] = props.picker.accounts;
            Object.assign(main, { fiveHour: null, weekly: used(41) });
            Object.assign(spare, { fiveHour: used(82), weekly: used(100, '2020-01-01T00:00:00Z') });
            props.picker.accounts.push(
                { ...spare, id: 90, name: 'Key', kind: 'api_key', fiveHour: null, weekly: null },
                { ...spare, id: 91, name: 'New', fiveHour: null, weekly: null },
                { ...spare, id: 92, name: 'Old', usable: false },
            );
        });
        await openMenu(page);

        await expect(page.getByTestId('account-picker-heads')).toHaveText('Used5-hourWeekly');
        await expect(row(page, 'Main')).toHaveAccessibleDescription('5-hour: No limit Weekly: 41% used');
        // The weekly limit of Spare reset since the page was made.
        await expect(row(page, 'Spare')).toHaveAccessibleDescription('5-hour: 82% used Weekly: 0% used');
        await expect(row(page, 'Key')).toContainText('No limits');
        await expect(row(page, 'New')).toContainText('No reading yet');
        await expect(row(page, 'Old (needs a new secret)')).not.toContainText('%');
    });

    test('leaves out the 5-hour column when no account has that limit', async ({ yak, page }) => {
        await yak.open('new-thread/ready', (props) => {
            props.picker.accounts.forEach((account: { weekly: unknown }) => { account.weekly = used(41); });
        });
        await openMenu(page);

        await expect(page.getByTestId('account-picker-heads')).toHaveText('UsedWeekly');
        await expect(row(page, 'Main')).not.toContainText('No limit');
    });

    test('shows no column heads before the first reading', async ({ yak, page }) => {
        await yak.open('new-thread/ready');
        await openMenu(page);

        await expect(row(page, 'Main')).toContainText('No reading yet');
        await expect(page.getByTestId('account-picker-heads')).toHaveCount(0);
    });
});

test.describe('the account follows the repository', () => {
    const SPARE = 2;
    const openRouted = (yak: any) => yak.open('new-thread/ready', (props: any) => {
        props.picker.defaultsByRepo['acme/site'].accountId = SPARE;
    });
    const account = (page: any) => page.getByRole('button', { name: 'Claude account' });
    const pickRepository = async (page: any, name: string) => {
        await page.getByTestId('start-thread-repo').click();
        await page.getByTestId('repo-option').filter({ hasText: name }).click();
    };

    test('another repository switches it, also after a pick by hand', async ({ yak, page }) => {
        await openRouted(yak);
        yak.answer('POST', '/threads', () => {});
        await expect(account(page)).toContainText('Main');

        await pickRepository(page, 'site');
        await expect(account(page)).toContainText('Spare');

        await account(page).click();
        await page.getByRole('menuitemcheckbox', { name: 'Main', exact: true }).click();
        await expect(page.getByTestId('start-account-mismatch')).toContainText('acme/site is set to run on Spare.');
        await page.getByRole('button', { name: 'Use Spare' }).click();
        await expect(account(page)).toContainText('Spare');
        await expect(page.getByTestId('start-account-mismatch')).toHaveCount(0);

        await account(page).click();
        await page.getByRole('menuitemcheckbox', { name: 'Main', exact: true }).click();
        await pickRepository(page, 'api');
        await pickRepository(page, 'site');
        await expect(account(page)).toContainText('Spare');

        await description(page).fill('Fix the footer');
        await page.getByTestId('start-thread-submit').click();
        expect((await yak.waitForSent('POST', '/threads')).body).toMatchObject({ repo: 'acme/site', claude_account_id: null });
    });

    const pickSpare = async (page: any) => {
        await account(page).click();
        await page.getByRole('menuitemcheckbox', { name: 'Spare', exact: true }).click();
        await expect(account(page)).toContainText('Spare');
    };

    test('a repository picked with @ drops the account picked by hand', async ({ yak, page }) => {
        await yak.open('new-thread/ready');
        await pickSpare(page);

        await description(page).fill('Fix the cart @sit');
        await page.getByTestId('at-repo-option').click();

        await expect(page.getByTestId('start-thread-repo')).toContainText('site');
        await expect(account(page)).toContainText('Main');
    });

    test('a pull request link of another repository drops the account picked by hand', async ({ yak, page }) => {
        yak.answer('GET', '/threads/new/existing-work', { json: { state: 'ready', data: null, pullRequests: [{ repo: 'acme/site', number: 12, title: 'Fix the footer', branch: 'fix-footer', isFork: false, thread: null }], branches: [] } });
        await yak.open('new-thread/ready');
        await pickSpare(page);

        await description(page).focus();
        await page.keyboard.insertText('Finish https://github.com/acme/site/pull/12');

        await expect(page.getByTestId('start-thread-repo')).toContainText('site');
        await expect(account(page)).toContainText('Main');
    });

    test('a second repository on another account gets a warning, and the thread can start', async ({ yak, page }) => {
        await openRouted(yak);
        yak.answer('GET', '/threads/new/repository-access', { json: { allowed: true, reason: null, state: 'ready' } });
        await page.evaluate(() => localStorage.setItem('yak.newThreadDraft', JSON.stringify({ description: 'Fix the footer', repositories: [{ repo: 'acme/site', role: 'changes' }] })));
        await page.reload();

        await expect(account(page)).toContainText('Main');
        await expect(page.getByTestId('start-account-mismatch')).toContainText('acme/site is set to run on Spare.');
        await expect(page.getByTestId('start-thread-submit')).toBeEnabled();
    });
});

test('names the broken repo default and the account the task runs on', async ({ yak, page }) => {
    await yak.open('new-thread/broken-default');

    await expect(page.getByText('Your default for this repo, Old, needs a new secret, so this task runs on your default account, Fresh.')).toBeVisible();
    await expect(page.getByText('Replace the secret')).toBeVisible();
});

test('shows the connect-an-account state instead of the form when every account is unusable', async ({ yak, page }) => {
    await yak.open('new-thread/no-account');

    await expect(page.getByTestId('new-thread-no-account')).toContainText('Connect a Claude account');
    await expect(description(page)).toHaveCount(0);

    await page.getByTestId('new-thread-add-account').click();

    await expect(page.getByText('claude setup-token')).toBeVisible();
});

test('shows the way to a first repository instead of the form', async ({ yak, page }) => {
    await yak.open('new-thread/ready', (props) => {
        props.repos = [];
        props.defaultRepo = null;
    });

    await expect(page.getByTestId('repository-access')).toHaveAttribute('data-view', 'empty');
    await expect(description(page)).toHaveCount(0);
    await expect(page.getByTestId('access-add-repository')).toHaveAttribute('href', '/repos/create');
});

test.describe('while the repository is being set up', () => {
    test('shows a setup strip and queues the change', async ({ yak, page }) => {
        await yak.open('new-thread/setting-up');
        yak.answer('POST', '/threads', () => {});

        await expect(page.getByTestId('new-thread-repo-setting-up')).toContainText('Setting up acme/app');
        await expect(page.getByText('Your thread starts as soon as it is ready.')).toBeVisible();
        await expect(page.getByText('Queue change')).toBeVisible();

        await description(page).fill('Fix the flaky checkout test');
        await page.getByTestId('start-thread-submit').click();

        await yak.waitForSent('POST', '/threads');
    });

    test('keeps Start enabled when the setup failed, and says why and that the thread starts once setup runs', async ({ yak, page }) => {
        await yak.open('new-thread/setting-up', (props) => {
            props.repos[0].setupStatus = 'failed';
            props.repos[0].setupFailure = "the setup can't run right now because the Claude account hit its usage limit (resets 13:00 UTC)";
        });
        yak.answer('POST', '/threads', () => {});

        await expect(page.getByTestId('new-thread-repo-setup-failure')).toContainText('the Claude account hit its usage limit (resets 13:00 UTC).');
        await expect(page.getByTestId('new-thread-repo-setup-failure')).toContainText('the thread starts once setup has run');
        await expect(page.getByText('Open repository')).toBeVisible();

        await description(page).fill('Fix the flaky checkout test');

        await expect(page.getByTestId('start-thread-submit')).toBeEnabled();
        await page.getByTestId('start-thread-submit').click();

        await yak.waitForSent('POST', '/threads');
    });
});

test.describe('in the new-thread dialog', () => {
    test('shows the way to a first repository and closes it with Not now', async ({ yak, page }) => {
        await yak.open('thread/working', (props) => {
            props.newThread = { repos: [], picker: { accounts: [], defaultsByRepo: {}, models: [] }, defaultRepo: null, defaultVisibility: 'team', lastPicks: null };
        });

        await page.getByTestId('new-thread').click();

        await expect(page.getByTestId('repository-access')).toBeVisible();
        await page.getByTestId('new-thread-not-now').click();
        await expect(page.getByTestId('new-thread-dialog')).toHaveCount(0);
    });

    test('opens the account dialog in place from the connect-an-account state', async ({ yak, page }) => {
        const ready = await yak.open('new-thread/ready');
        await yak.open('thread/working', (props) => {
            props.newThread = { repos: ready.props.repos, picker: { ...ready.props.picker, accounts: [] }, defaultRepo: ready.props.defaultRepo, defaultVisibility: 'team', lastPicks: null };
        });

        await page.getByTestId('new-thread').click();
        await page.getByTestId('new-thread-add-account').click();

        await expect(page.getByText('claude setup-token')).toBeVisible();
        expect(new URL(page.url()).pathname).toBe('/threads/thread01');
    });

    test('shows the form in the open dialog once an account is added', async ({ yak, page }) => {
        const ready = await yak.open('new-thread/ready');
        const { repos, picker, defaultRepo } = ready.props;
        await yak.open('thread/working', (props) => {
            props.newThread = { repos, picker: { ...picker, accounts: [] }, defaultRepo, defaultVisibility: 'team', lastPicks: null };
        });
        await page.getByTestId('new-thread').click();
        await page.getByTestId('new-thread-add-account').click();
        await expect(page.getByText('claude setup-token')).toBeVisible();

        // Only the reload of the page's prop brings the account: the dialog's own read never answers again.
        yak.answer('GET', '/threads/new/form', () => new Promise(() => {}));
        yak.props.newThread.picker = picker;
        await page.keyboard.press('Escape');

        await expect(page.getByTestId('new-thread-dialog').getByTestId('start-thread-description')).toBeVisible();
    });
});
