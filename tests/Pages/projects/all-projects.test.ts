import { expect, test } from '../support/yak.ts';

test.describe('all projects', () => {
    test('finds a project by the number of its ticket, and offers a new one when nothing has the name', async ({ yak, page }) => {
        await yak.open('projects/all');
        const search = page.getByPlaceholder('Find a project by name or number');

        await search.fill('ENG-214');
        await expect(page.getByTestId('projects-yours')).toContainText('Usage billing');
        await expect(page.getByTestId('projects-team')).toHaveCount(0);

        await search.fill('Gift cards');
        await page.getByRole('button', { name: 'New project "Gift cards"' }).click();
        // In the dialog the fields stand below each other, and the name keeps the height of a field.
        await expect(page.getByTestId('project-name')).toHaveCSS('height', '40px');
        await page.getByTestId('project-create').click();
        expect((await yak.waitForSent('POST', '/projects')).body).toMatchObject({ name: 'Gift cards' });
    });

    test('gives projects of another tone another mountain', async ({ yak, page }) => {
        await yak.open('projects/all');

        const marks = await page.getByTestId('project-mark').evaluateAll((all) => all.map((mark) => `${mark.getAttribute('data-tone')} ${mark.querySelector('path')?.getAttribute('d')}`));
        const shapes = new Set(marks.map((mark) => mark.slice(2)));
        expect(shapes.size).toBeGreaterThan(1);
        expect(shapes.size).toBe(new Set(marks).size);
    });

    test('pins a project and uses one that is only in Linear', async ({ yak, page }) => {
        await yak.open('projects/all');

        await page.getByTestId('project-row-prjct013').getByRole('button', { name: /Pin/ }).click();
        await yak.waitForSent('PUT', '/projects/prjct013/pin');
        await page.getByRole('button', { name: 'Use Idea 2 from Linear in Yak' }).click();
        expect((await yak.waitForSent('POST', '/projects/linear')).body).toMatchObject({ linear_project: 'lin-2' });
    });

    test('says when Linear does not answer, and keeps the projects of Yak', async ({ yak, page }) => {
        await yak.open('projects/all', (props) => { props.linear = { ...props.linear, state: 'unreachable', data: null }; });

        await expect(page.getByTestId('projects-linear-down')).toContainText('Linear does not answer.');
        await expect(page.getByText('Mobile app')).toBeVisible();
    });

    test('makes the first project from one field, and shows a name that is taken', async ({ yak, page }) => {
        await yak.open('projects/none');
        yak.answer('POST', '/projects', () => { yak.props.errors = { name: 'A project has this name already.' }; });

        await page.getByTestId('project-name').fill('Checkout');
        await page.keyboard.press('Enter');

        await expect(page.getByTestId('project-name-error')).toHaveText('A project has this name already.');
        await expect(page.getByTestId('project-name')).toHaveValue('Checkout');
    });
});

test.describe('the projects in the sidebar', () => {
    test('stand above the threads with how many wait, and every row names its project', async ({ yak, page }) => {
        await yak.open('projects/all');

        await expect(page.getByTestId('sidebar-project-prjct011')).toHaveText('Usage billing1 thread waits for you');
        await expect(page.getByTestId('all-projects')).toContainText('All projects');
        await expect(page.getByTestId('thread-row-thread21')).toContainText('Usage billing');
    });

    test('a starred row keeps the name of its project when the list is grouped by project', async ({ yak, page }) => {
        await yak.open('projects/all', (props) => {
            const list = props.threadList;
            const rows = [...list.needsYou, ...list.threads];
            list.arrangement = { ...list.arrangement, grouping: 'project' };
            list.starred = rows.filter((row: { id: string }) => row.id === 'thread21');
            list.needsYou = list.needsYou.filter((row: { id: string }) => row.id !== 'thread21');
            list.threads = list.threads.filter((row: { id: string }) => row.id !== 'thread21');
        });

        await expect(page.getByTestId('thread-group-starred').getByTestId('thread-row-thread21')).toContainText('Usage billing');
    });
});
