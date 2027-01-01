import { expect, test } from '../support/yak.ts';

const project = '/projects/prjct001';

test.describe('a project', () => {
    test('stands in its own mountains', async ({ yak, page }) => {
        await yak.open('projects/full');

        await expect(page.getByTestId('project-header').getByTestId('project-land')).toBeVisible();
    });

    test('answers the question of a thread in place', async ({ yak, page }) => {
        await yak.open('projects/full');

        await page.getByTestId('project-thread-thread01').getByRole('button', { name: 'Never' }).click();
        expect((await yak.waitForSent('POST', /open-questions/)).body).toMatchObject({ answers: ['Never'], id: 'q1' });
    });

    test('starts the next thread with the keyboard', async ({ yak, page }) => {
        await yak.open('projects/full');

        await page.getByRole('textbox', { name: 'What should Yak do next?' }).fill('Add gift cards');
        await page.keyboard.press('Enter');
        expect((await yak.waitForSent('POST', '/threads')).body).toMatchObject({ description: 'Add gift cards', project: 'prjct001' });
    });

    test('links to the Linear project that a person picks', async ({ yak, page }) => {
        yak.answer('GET', '/projects/list', { json: { projects: [], linear: { state: 'fresh', data: [{ id: 'lin-3', name: 'Newsletter', number: null, statusType: 'started' }], updatedAt: null, error: null } } });
        await yak.open('projects/full');

        await page.getByTestId('project-link-linear').click();
        await page.getByTestId('project-menu-row-linear:lin-3').click();
        expect((await yak.waitForSent('PUT', `${project}/linear`)).body).toMatchObject({ linear_project: 'lin-3' });
    });

    test('says only how many threads and files of closed repositories there are', async ({ yak, page }) => {
        await yak.open('projects/full');

        await expect(page.getByTestId('project-page')).toContainText('1 more thread is in a repository that you cannot open on GitHub.');
        await expect(page.getByTestId('project-hidden-files')).toHaveText('1 more file comes from a thread that you cannot open.');
        await expect(page.getByText('Charge the card twice at most')).toHaveCount(0);
    });

    test('shows the text of a teammate who was faster, before mine takes its place', async ({ yak, page }) => {
        await yak.open('projects/full');
        yak.answer('PATCH', project, () => {
            yak.props.flash = { ...yak.props.flash, id: 'late', error: 'Priya changed the text.' };
            yak.props.project = { ...yak.props.project, instructions: 'Theirs', instructionsChangedAt: '2026-03-02T09:29:00+00:00' };
        });

        await page.getByTestId('project-instructions-edit').click();
        await page.getByTestId('project-instructions-text').fill('Mine');
        await page.getByTestId('project-instructions-save').click();

        await expect(page.getByTestId('project-instructions-conflict')).toContainText('Theirs');
        await expect(page.getByTestId('project-instructions-text')).toHaveValue('Mine');
        await page.getByTestId('project-instructions-save').click();
        expect((await yak.waitForSent('PATCH', project, 2)).body).toMatchObject({ instructions: 'Mine', changed_at: '2026-03-02T09:29:00+00:00' });
    });

    test('takes a new decision and removes one', async ({ yak, page }) => {
        await yak.open('projects/full');

        await page.getByTestId('project-decision-add').click();
        await page.getByTestId('project-decision-text').fill('Prices show the tax.');
        await page.getByTestId('project-decision-save').click();
        expect((await yak.waitForSent('POST', `${project}/decisions`)).body).toMatchObject({ text: 'Prices show the tax.' });

        await page.getByTestId('project-decision-pdecs002').hover();
        await page.getByRole('button', { name: 'Remove "The button says "Pay now", not "Submit"."' }).click();
        await yak.waitForSent('DELETE', `${project}/decisions/pdecs002`);
    });

    test('closes from the menu with Undo, and a closed one opens again', async ({ yak, page }) => {
        await yak.open('projects/full');
        yak.answer('POST', `${project}/close`, () => {
            yak.props.project = { ...yak.props.project, isClosed: true, closed: { at: '2026-03-02T09:30:00+00:00', reason: 'person', byName: 'you' } };
            yak.props.flash = { ...yak.props.flash, id: 'closed', success: 'Checkout redesign is closed.', undo: `${project}/open` };
        });

        await page.getByTestId('project-more').click();
        await page.getByTestId('project-menu-close').click();

        await expect(page.getByText('3 open threads stay open and in your sidebar.')).toBeVisible();
        await page.getByRole('button', { name: 'Undo' }).click();
        await yak.waitForSent('POST', `${project}/open`);
    });

    test('says that Linear closed it', async ({ yak, page }) => {
        await yak.open('projects/full', (props) => {
            props.project = { ...props.project, isClosed: true, closed: { at: '2026-03-01T09:30:00+00:00', reason: 'linear_canceled', byName: null } };
        });

        await expect(page.getByTestId('project-page')).toContainText('Canceled in Linear');
    });

    test('offers the threads that I started, and says that a private one becomes visible', async ({ yak, page }) => {
        await yak.open('projects/empty');

        await expect(page.getByTestId('bring-in-thread12')).toContainText('Private now. Here the whole team sees it.');
        await page.getByRole('button', { name: 'Bring in Let people sign in with a passkey' }).click();
        expect((await yak.waitForSent('PUT', '/threads/thread12/project')).body).toMatchObject({ project: 'prjct002', seen: null });
    });
});
