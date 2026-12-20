import { expect, test } from '../support/yak.ts';

test.describe('the board', () => {
    test('draws the boxes and the edges between them, with the counts of two weeks', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight');

        await expect(page.getByTestId('automation-board')).toBeVisible();
        for (const box of ['when', 'where', 'prompt', 'mem', 'threads', 'tell']) {
            await expect(page.getByTestId(`box-${box}`)).toBeVisible();
        }
        await expect(page.getByTestId('box-gate')).toBeVisible();
        await expect(page.getByTestId('board-never')).toHaveText('No automation merges, deploys, releases, deletes data or spends money.');
        await expect(page.getByTestId('crumb-automations')).toHaveAttribute('href', '/automations');
        await expect(page.getByTestId('figures')).toBeVisible();
        await expect(page.getByTestId('chart')).toBeVisible();
        await expect(page.getByTestId('versions-button')).toBeVisible();
    });

    test('shows a fresh automation with no runs and no readings, and offers to try it', async ({ yak, page }) => {
        await yak.open('automation-board/fresh');

        await expect(page.getByTestId('no-runs')).toBeVisible();
        await expect(page.getByTestId('strip-try')).toBeVisible();
        await expect(page.getByTestId('memory-empty')).toBeVisible();
        await expect(page.getByTestId('ledger-empty')).toBeVisible();
    });

    test('shows the skeletons until the deferred numbers land', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight', undefined, undefined, (saved) => {
            saved.deferredProps = { board: ['counts', 'value', 'cost'] };
            delete saved.props.counts;
            delete saved.props.value;
            delete saved.props.cost;
        });

        await expect(page.getByTestId('automation-board')).toBeVisible();
        await expect(page.getByTestId('chart-loading')).toBeVisible();
    });

    test('says why it is off, and turns on again', async ({ yak, page }) => {
        await yak.open('automation-board/paused');

        const banner = page.getByTestId('banner-paused');
        await expect(banner).toContainText('Nobody looked at its work for 14 days.');
        await banner.getByRole('button', { name: 'Turn on again' }).click();

        const sent = await yak.waitForSent('POST', /^\/automations\/[^/]+\/toggle$/);
        expect(sent.body).toMatchObject({ on: true });
    });

    test('shows a built-in on the same page', async ({ yak, page }) => {
        await yak.open('automation-board/built-in');

        await expect(page.getByTestId('automation-board')).toBeVisible();
        await expect(page.getByTestId('box-prompt')).toBeVisible();
    });
});

test.describe('the inspector', () => {
    test('opens a box, counts what changed under Advanced, and saves it', async ({ yak, page }) => {
        const saved = await yak.open('automation-board/fortnight');
        yak.answer('PATCH', /^\/automations\/[^/]+$/, () => undefined);

        await page.getByTestId('box-prompt').click();
        await expect(page.getByTestId('inspector')).toBeVisible();
        await expect(page.getByTestId('inspector-save')).toBeDisabled();
        await page.getByLabel('Prompt').fill('Find the slowest job in CI.');
        await page.getByTestId('inspector-save').click();

        const sent = await yak.waitForSent('PATCH', new RegExp(`^/automations/${saved.props.automation.id}$`));
        expect(sent.body).toMatchObject({ prompt: 'Find the slowest job in CI.' });
    });

    test('gives one repository fewer runs a day under Advanced, and keeps the other limits', async ({ yak, page }) => {
        const saved = await yak.open('automation-board/fortnight');
        yak.answer('PATCH', /^\/automations\/[^/]+$/, () => undefined);

        await page.getByTestId('box-where').click();
        await page.getByTestId('inspector').getByRole('button', { name: /Advanced/ }).click();
        await expect(page.getByTestId('repository-limits')).toBeVisible();
        await page.getByLabel('Runs a day in acme/app').fill('1');
        await expect(page.getByTestId('inspector').getByText('1 changed')).toBeVisible();
        await page.getByTestId('inspector-save').click();

        const sent = await yak.waitForSent('PATCH', new RegExp(`^/automations/${saved.props.automation.id}$`));
        expect(sent.body).toMatchObject({ guardrails: { open_at_once: 6, repositories: { 'acme/app': { runs_per_day: 1 } } } });
    });

    test('says so, with a way to try again, when the save cannot reach the server', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight');
        await page.route(/\/automations\/[^/]+$/, (route) => (route.request().method() === 'PATCH' ? route.abort('failed') : route.fallback()));

        await page.getByTestId('box-prompt').click();
        await page.getByLabel('Prompt').fill('Something else.');
        await page.getByTestId('inspector-save').click();

        await expect(page.getByTestId('save-error')).toContainText('Could not reach Yak');
        await expect(page.getByTestId('save-error').getByRole('button', { name: 'Try again' })).toBeVisible();
    });

    test('explains the prompt, and folds the instructions for one repository until asked', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight', undefined, undefined, (saved) => {
            saved.props.automation.repositoryNotes = {};
        });

        await page.getByTestId('box-prompt').click();
        await expect(page.getByTestId('inspector')).toContainText('What Claude does on each run, in plain words.');
        await expect(page.getByTestId('repository-instructions')).toHaveCount(0);

        await page.getByTestId('repository-instructions-add').click();
        await expect(page.getByTestId('repository-instructions').getByRole('textbox')).toHaveCount(2);
    });

    test('closes on Escape', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight');

        await page.getByTestId('box-threads').click();
        await expect(page.getByTestId('inspector')).toHaveAttribute('data-open', 'true');
        await page.keyboard.press('Escape');
        await expect(page.getByTestId('inspector')).toHaveAttribute('data-open', 'false');
    });
});

test.describe('what needs a person', () => {
    test('starts a draft with one click', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight');
        yak.answer('POST', /^\/automations\/[^/]+\/drafts\/[^/]+\/start$/, () => undefined);

        await expect(page.getByRole('heading', { name: /Needs you/ })).toBeVisible();
        await expect(page.getByTestId('needs-you-summary')).toHaveText('1 draft, 1 suggestion');
        await expect(page.getByTestId('need-draft')).toHaveCount(1);
        await expect(page.getByTestId('need-draft')).toContainText('Draft fix');
        await page.getByTestId('draft-start').click();

        await yak.waitForSent('POST', /\/drafts\/[^/]+\/start$/);
    });

    test('skips a draft with a reason', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight');
        yak.answer('POST', /^\/automations\/[^/]+\/drafts\/[^/]+\/skip$/, () => undefined);

        await page.getByTestId('draft-skip').click();
        await page.getByLabel('Why skip it? It goes into memory.').fill('infra owns the images');
        await page.getByRole('button', { name: 'Skip it' }).click();

        const sent = await yak.waitForSent('POST', /\/drafts\/[^/]+\/skip$/);
        expect(JSON.stringify(sent.body)).toContain('infra owns the images');
    });

    test('accepts a suggestion', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight');
        yak.answer('POST', /\/suggestions\/[^/]+\/accept$/, () => undefined);

        await expect(page.getByTestId('need-suggestion')).toContainText('It stopped three times at the limit this week.');
        await expect(page.getByTestId('need-suggestion')).toContainText('Suggestion');
        await page.getByTestId('suggestion-accept').click();

        await yak.waitForSent('POST', /\/suggestions\/[^/]+\/accept$/);
    });

    test('points at the run that waits for an answer', async ({ yak, page }) => {
        await yak.open('automation-board/waiting');

        await expect(page.getByTestId('need-question')).toBeVisible();
        await expect(page.getByTestId('memory-lock')).toBeVisible();
    });
});

test.describe('the ledger', () => {
    test('undoes an effect that can be undone', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight');
        yak.answer('POST', /\/effects\/[^/]+\/undo$/, () => undefined);

        await expect(page.getByTestId('ledger-row')).toHaveCount(2);
        await page.getByTestId('effect-undo').click();

        await yak.waitForSent('POST', /\/effects\/[^/]+\/undo$/);
    });
});

test.describe('the runs', () => {
    test('opens the detail of a run from the strip, and replays it', async ({ yak, page }) => {
        const saved = await yak.open('automation-board/fortnight');
        const run = saved.props.runs.find((one: { threads: unknown[] }) => one.threads.length > 0);

        await page.getByTestId(`run-cell-${run.id}`).click();

        await expect(page.getByTestId('run-detail')).toBeVisible();
        await expect(page.getByTestId('board-replay')).toBeVisible();
    });
});

test.describe('the memory', () => {
    test('saves what a person wrote, against the version they saw', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight');
        yak.answer('PUT', /\/memory\/.+$/, () => undefined);

        await page.getByTestId('memory-editor').getByRole('textbox').first().click();
        await page.keyboard.type('\n- Never run on Fridays');
        await page.getByTestId('memory-save').click();

        const sent = await yak.waitForSent('PUT', /\/memory/);
        expect(JSON.stringify(sent.body)).toContain('Never run on Fridays');
    });

    test('restores an earlier version from the history and closes it', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight');
        const versions = [
            { id: 12, number: 2, content: '# Now', runId: null, userId: 1, by: 'Priya Shah', note: null, createdAt: '2026-03-01T08:00:00+00:00' },
            { id: 11, number: 1, content: '# Before', runId: 7, userId: null, by: null, note: null, createdAt: '2026-02-20T08:00:00+00:00' },
        ];
        yak.answer('GET', /\/memory\/acme/, () => ({ json: { versions } }));
        yak.answer('POST', /\/memory\/.+\/11\/restore$/, () => ({ json: { versions } }));

        await page.getByRole('button', { name: 'History' }).click();
        const history = page.getByTestId('memory-history-list');
        await expect(history).toContainText('Priya Shah');
        await expect(history).toContainText('a run');
        await history.getByRole('button', { name: 'Restore' }).click();

        await yak.waitForSent('POST', /\/11\/restore$/);
        await expect(history).toBeHidden();
    });

    test('shows the other version when someone saved first', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight');
        await page.route(/\/memory\//, (route) => route.request().method() === 'PUT'
            ? route.fulfill({ status: 409, contentType: 'application/json', body: JSON.stringify({ current: { number: 9, content: '# Someone else wrote this', by: 'Priya Shah' } }) })
            : route.fallback());

        await page.getByTestId('memory-editor').getByRole('textbox').first().click();
        await page.keyboard.type('\n- Mine');
        await page.getByTestId('memory-save').click();

        await expect(page.getByTestId('memory-conflict')).toBeVisible();
    });
});

test.describe('on a phone', () => {
    test('stacks the columns and keeps the page inside the screen', async ({ yak, page }) => {
        await page.setViewportSize({ width: 375, height: 800 });
        await yak.open('automation-board/fortnight');

        await expect(page.getByTestId('box-prompt')).toBeVisible();
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        expect(overflow).toBeLessThanOrEqual(0);
    });
});

test.describe('the panel polish', () => {
    test('asks before it discards an edited prompt, and keeping it keeps the text', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight');

        await page.getByTestId('box-prompt').click();
        await page.getByRole('textbox', { name: 'Prompt' }).fill('Something else entirely.');
        await page.keyboard.press('Escape');

        await expect(page.getByTestId('inspector-discard-ask')).toHaveText('Discard your changes?');
        await expect(page.getByTestId('inspector')).toHaveAttribute('data-open', 'true');

        await page.getByTestId('inspector-keep').click();
        await expect(page.getByTestId('inspector-discard-ask')).toHaveCount(0);
        await expect(page.getByRole('textbox', { name: 'Prompt' })).toHaveValue('Something else entirely.');

        await page.getByRole('button', { name: 'Cancel' }).click();
        await page.getByTestId('inspector-discard').click();
        await expect(page.getByTestId('inspector')).toHaveAttribute('data-open', 'false');
    });

    test('picks a repository in the Where box by typing part of its name', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight', undefined, undefined, (saved) => {
            saved.props.options.repositories = [...saved.props.options.repositories, 'acme/billing', 'acme/web'];
        });

        await page.getByTestId('box-where').click();
        const search = page.getByTestId('inspector').getByRole('combobox', { name: 'Add a repository' });
        await search.click();
        await search.fill('bill');
        await expect(page.getByRole('option')).toHaveText(['acme/billing']);
        await page.getByRole('option').first().click();

        await expect(page.getByTestId('inspector-save')).toBeEnabled();
    });
});
