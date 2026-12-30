import { expect, savedPage, test, type Yak } from '../support/yak.ts';

/* The Open view of Observations and its group in the thread list. `observations/open-every-section` has ten errors: three with Jane or Priya as the owner. */
type Json = any; // eslint-disable-line @typescript-eslint/no-explicit-any
const everySection = 'observations/open-every-section';
const isDeferred = (page: Json) => {
    delete page.props.errorFixes;
    page.deferredProps = { default: ['errorFixes'] };
};

/** Answers the visits of the page itself; `errors` comes only when it is asked for, as from the server. */
function answerErrors(yak: Yak, errors: () => { status: number; body: string } | Json): void {
    const saved = savedPage(everySection);
    yak.answer('GET', '/observations/open', async (_, headers) => {
        if (headers['x-inertia'] !== 'true') {
            return undefined;
        }
        const answer = await errors();

        return answer.status === undefined ? { json: { ...saved, props: { errors: {}, errorFixes: answer } }, headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' } } : answer;
    });
}

test('shows each error in its section, with who has it and a claim for the free ones', async ({ yak, page }) => {
    await yak.open(everySection);
    const row = (id: string) => page.getByTestId(`error-${id}`);

    await expect(page.locator('[data-testid="error-fixes-page"] section h2')).toHaveText([/^Asks a question\s*1$/, /^Needs a look\s*1$/, /^Has a fix\s*2$/, /^Yak works on it\s*1$/, /^Fixed today\s*1$/, /^Nothing to merge\s*4$/]);
    await expect(page.getByTestId('errors-asks')).toContainText('May an order have no address?');
    await expect(page.getByTestId('errors-look')).toContainText('The sandbox did not start.');
    await expect(row('error002').getByTestId('error-owner-error002')).toHaveText('Priya has it');
    await expect(row('error003').getByTestId('error-owner-error003')).toHaveText('Yours');
    await expect(page.getByTestId('error-claim-error002')).toHaveCount(0);
    await expect(page.getByTestId('error-claim-error006')).toHaveCount(0);
    await expect(row('error004')).toContainText('#42');

    await page.getByTestId('errors-quiet-alert').click();
    await expect(page.getByTestId('errors-quiet').getByRole('link')).toHaveText(['Timeout in the nightly import', 'Connection reset while sending a webhook']);
});

test('a claimed error stays in its section and gets a name', async ({ yak, page }) => {
    await yak.open(everySection);
    yak.answer('POST', '/threads/error001/claim', () => {
        yak.props.errorFixes.rows.find((row: Json) => row.id === 'error001').errorOwner = { name: 'Jane Cooper', isYou: true };
    });

    await page.getByTestId('error-claim-error001').click();

    await expect(page.getByTestId('errors-asks').getByTestId('error-owner-error001')).toHaveText('Yours');
    await expect(page.getByTestId('error-claim-error001')).toHaveCount(0);
});

test('a claim that fails says so on its row', async ({ yak, page }) => {
    await yak.open(everySection);
    yak.answer('POST', '/threads/error001/claim', { status: 500, body: 'Server error' });

    await page.getByTestId('error-claim-error001').click();

    await expect(page.getByTestId('error-error001').getByRole('alert')).toHaveText('Could not claim');
    await expect(page.getByTestId('error-claim-error001')).toHaveText('Try again');
});

test('closes the errors with nothing to merge after a question, but not the one a teammate has', async ({ yak, page }) => {
    await yak.open(everySection);
    let tries = 0;
    yak.answer('POST', '/observations/open/close', () => {
        tries += 1;

        const { errorFixes } = yak.props;
        Object.assign(errorFixes, tries === 1 ? {} : { quiet: errorFixes.quiet.filter((error: Json) => error.owner !== null), quietCount: 1 });

        return tries === 1 ? { status: 500, body: 'Server error' } : undefined;
    });
    const close = page.getByTestId('errors-close-all');

    await expect(close).toHaveText('Close 3');
    await close.click();
    await expect(page.getByRole('alertdialog')).toContainText('Close 3 threads?');
    expect(yak.sentTo('POST', '/observations/open/close')).toHaveLength(0);
    await page.getByTestId('errors-close-confirm').click();
    await expect(page.getByTestId('errors-close-failed')).toBeVisible();
    await close.click();
    await page.getByTestId('errors-close-confirm').click();

    await expect(page.getByTestId('errors-quiet').getByRole('heading')).toHaveText(/^Nothing to merge\s*1$/);
    await expect(page.getByTestId('errors-close-failed')).toHaveCount(0);
    await expect(close).toHaveCount(0);
    expect(yak.sentTo('POST', '/observations/open/close').at(-1)?.body.threads.toSorted()).toEqual(['error007', 'error008', 'error010']);
});

test('one repository leaves only its own errors, also in what the button closes', async ({ yak, page }) => {
    await yak.open(everySection);

    await page.getByTestId('errors-repos').getByRole('button', { name: /^web/ }).click();

    await expect(page.getByTestId('errors-asks')).toHaveCount(0);
    await expect(page.getByTestId('errors-ready').locator('li')).toHaveCount(1);
    await expect(page.getByTestId('errors-close-all')).toHaveText('Close all 1');
});

test('the column narrows the list by section, repository and start together, and a second click takes a pick away', async ({ yak, page }) => {
    await yak.open(everySection);
    const line = (group: string, name: RegExp) => page.getByTestId(group).getByRole('button', { name });

    await expect(page.getByTestId('errors-waiting')).toHaveText('2 without an owner');
    await line('errors-sections', /^Asks a question/).click();
    await expect(page.locator('[data-testid="error-fixes-page"] li')).toHaveCount(1);
    await expect(page.getByTestId('errors-quiet')).toHaveCount(0);
    await line('errors-repos', /^web/).click();
    await expect(page.getByTestId('errors-no-match')).toContainText('Nothing matches these filters');
    await line('errors-sections', /^Asks a question/).click();
    await expect(page.getByTestId('errors-ready')).toBeVisible();
    await line('errors-kinds', /^Broken previews/).click();
    await page.getByTestId('errors-no-match').getByRole('button', { name: 'Clear filters' }).click();

    await expect(page.getByTestId('errors-quiet')).toBeVisible();
    await expect(line('errors-repos', /^All/)).toHaveAttribute('aria-pressed', 'true');
});

test('a picked section lets go once the last open error is gone, so the fixes of today still show', async ({ yak, page }) => {
    await yak.open(everySection, ({ errorFixes }: Json) => {
        errorFixes.rows = errorFixes.rows.filter(({ section }: Json) => section === 'ready' || section === 'done');
        Object.assign(errorFixes, { quiet: [], quietCount: 0 });
    });
    await page.getByTestId('errors-sections').getByRole('button', { name: /^Has a fix/ }).click();
    await expect(page.getByTestId('errors-done')).toHaveCount(0);

    yak.props.errorFixes.rows = yak.props.errorFixes.rows.filter(({ section }: Json) => section === 'done');
    await page.clock.runFor(16_000);

    await expect(page.getByTestId('errors-calm')).toBeVisible();
    await expect(page.getByTestId('errors-done').locator('li')).toHaveCount(1);
});

test('the column says what each error without an owner waits for', async ({ yak, page }) => {
    await yak.open(everySection, ({ errorFixes }: Json) => (errorFixes.rows.find(({ id }: Json) => id === 'error002').errorOwner = null));

    await expect(page.getByTestId('errors-waiting')).toHaveText('3 without an owner');
    await expect(page.getByTestId('errors-waiting-words')).toHaveText('1 asks a question. 1 needs a look. 1 has a fix to review.');
});

test('a phone has the filters in one menu above the list', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 800 });
    await yak.open(everySection);

    await expect(page.getByTestId('errors-repos')).toBeHidden();
    await page.getByTestId('errors-view').click();
    await page.getByTestId('filter-repo').click();
    await page.getByTestId('filter-repo-acme/web').click();

    await expect(page.getByTestId('errors-view-filters')).toContainText('web');
    await expect(page.getByTestId('errors-asks')).toHaveCount(0);
});

test('the rail and the Open tab count the errors that wait for an owner, and a claim lowers both', async ({ yak, page }) => {
    await yak.open(everySection);
    yak.answer('POST', '/threads/error001/claim', () => {
        for (const errors of [yak.props.errorFixes.rows, yak.props.threadList.errorFixes]) {
            errors.find((row: Json) => row.id === 'error001').errorOwner = { name: 'Jane Cooper', isYou: true };
        }
    });

    await expect(page.getByTestId('rail-observations')).toHaveAccessibleName('Observations, 2 waiting');
    await expect(page.getByTestId('observations-unclaimed')).toHaveText('2 without an owner');
    await page.getByTestId('error-claim-error001').click();

    await expect(page.getByTestId('rail-observations-badge')).toHaveText('1');
    await expect(page.getByTestId('observations-unclaimed')).toHaveText('1 without an owner');
});

test('says that nothing is open, with a way to the timeline, and that Sentry does not answer', async ({ yak, page }) => {
    await yak.open('observations/open-empty', (props: Json) => (props.isSentryDown = true));

    await expect(page.getByTestId('errors-calm')).toContainText('Nothing is open');
    await expect(page.getByTestId('errors-calm').getByRole('link', { name: 'Open the timeline' })).toHaveAttribute('href', '/observations');
    await expect(page.getByTestId('errors-about').getByRole('link', { name: 'How observations work' })).toHaveAttribute('href', /threads\/#errors-yak-works-on$/);
    await expect(page.getByTestId('errors-sections')).toHaveCount(0);
    await expect(page.getByTestId('rail-observations-badge')).toHaveCount(0);
    await expect(page.getByTestId('errors-sentry-down')).toContainText('Yak cannot reach Sentry');
    await expect(page.getByTestId('thread-group-error-fixes')).toHaveCount(0);
});

test('switches between the open work and the timeline, with the thread list beside both', async ({ yak, page }) => {
    await yak.open(everySection);
    yak.serve('observations/timeline');
    const views = page.getByTestId('observation-views');

    await expect(views.getByRole('link', { name: /^Open/ })).toHaveAttribute('aria-current', 'page');
    await expect(page.getByTestId('rail-observations')).toHaveAttribute('aria-current', 'page');
    await views.getByRole('link', { name: 'Timeline' }).click();

    await expect(page).toHaveURL(/\/observations$/);
    await expect(views.getByRole('link', { name: 'Timeline' })).toHaveAttribute('aria-current', 'page');
    await expect(page.getByTestId('rail-observations')).toHaveAttribute('aria-current', 'page');
    await expect(page.getByTestId('sidebar-panel')).not.toHaveAttribute('aria-hidden', 'true');
});

test('shows that it loads, and offers another try when that fails', async ({ yak, page }) => {
    const { errorFixes: errors } = savedPage(everySection).props;
    let isUp = false;
    let answer = () => {};
    const held = new Promise<void>((resolve) => (answer = resolve));
    answerErrors(yak, () => (isUp ? errors : held.then(() => ({ status: 500, body: 'Server error' }))));
    await yak.open(everySection, undefined, undefined, isDeferred);

    await expect(page.getByTestId('errors-loading')).toBeVisible();
    answer();
    await expect(page.getByTestId('errors-failed')).toContainText('The errors did not load');
    isUp = true;
    await page.getByTestId('errors-failed').getByRole('button', { name: 'Try again' }).click();

    await expect(page.getByTestId('errors-asks')).toBeVisible();
});

test.describe('the group in the sidebar', () => {
    const open = (yak: Yak, collapsedGroups: string[] = []) => yak.open('threads/new', (props: Json) => {
        const { errorFixes, quietErrorCount } = savedPage(everySection).props.threadList;
        Object.assign(props.threadList, { errorFixes, quietErrorCount, collapsedGroups });
    });

    test('is folded at the foot of the list, with its questions, and opens the page', async ({ yak, page }) => {
        await open(yak);
        yak.serve(everySection);
        const group = page.getByTestId('thread-group-error-fixes');

        await expect(group).toBeInViewport();
        await expect(group.getByTestId('thread-group-count')).toHaveText('5');
        await expect(group.getByTestId('error-fixes-questions')).toHaveText('1 question');
        await expect(group.locator('[data-thread-row]')).toHaveCount(0);
        await group.getByTestId('error-fixes-link').click();

        await expect(page).toHaveURL(/\/observations\/open$/);
        await expect(group.getByTestId('error-fixes-link')).toHaveAttribute('aria-current', 'page');
    });

    test('unfolds to rows that a person can claim or that name their owner', async ({ yak, page }) => {
        await open(yak);
        const group = page.getByTestId('thread-group-error-fixes');

        await group.getByTestId('thread-group-toggle-error-fixes').click();

        await expect(group.locator('[data-thread-row]')).toHaveCount(5);
        await expect(group.locator('[data-thread-row="error002"]')).toContainText('Priya has it');
        await expect(group.locator('[data-thread-row="error003"]')).toContainText('Yours');
        await expect(group.getByTestId('thread-claim-error001')).toBeVisible();
        await expect(group.getByTestId('thread-claim-error002')).toHaveCount(0);
        await expect(group.getByTestId('error-fixes-quiet')).toHaveText('4 with nothing to merge');
    });
});
