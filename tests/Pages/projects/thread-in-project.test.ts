import { expect, test, type Yak } from '../support/yak.ts';
import type { ThreadProject } from '@/types/projects';

const own = '/threads/thread01/project';
const withoutProject = (change: Partial<ThreadProject> = {}) => (props: { project: ThreadProject }): void => {
    props.project = { current: null, canMove: true, question: null, offer: null, lastMoveId: null, ...change };
};
/** The menu reads every project when it opens. */
const answerList = (yak: Yak) => yak.answer('GET', '/projects/list', { json: { projects: [['prjct001', 'Checkout redesign'], ['prjct009', 'Search']].map(([id, name]) => ({ id, name, tone: 1, isClosed: false, isPinned: false, linearNumber: null, linearName: null, openThreadCount: 1, issueKeys: [] })), linear: { state: 'fresh', data: [{ id: 'lin-3', name: 'Newsletter', number: null, statusType: 'started' }], updatedAt: null, error: null } } });

test.describe('a thread in a project', () => {
    test('moves to another project with the keyboard alone', async ({ yak, page }) => {
        await yak.open('projects/thread');
        answerList(yak);

        await page.getByTestId('thread-project-menu').press('Enter');
        await page.getByTestId('project-menu-search').fill('sear');
        await expect(page.getByTestId('project-menu-row-prjct009')).toBeVisible();
        await page.keyboard.press('Enter');

        expect((await yak.waitForSent('PUT', own)).body).toMatchObject({ project: 'prjct009', seen: 'prjct001' });
    });

    test('goes to a project that is only in Linear', async ({ yak, page }) => {
        await yak.open('projects/thread', withoutProject());
        answerList(yak);

        await page.getByTestId('thread-project-add').click();
        await page.getByTestId('project-menu-search').fill('news');
        await page.getByTestId('project-menu-row-linear:lin-3').click();

        expect((await yak.waitForSent('PUT', own)).body).toMatchObject({ linear_project: 'lin-3', seen: null });
    });

    test('becomes a project with one press, and asks for another name when its title is taken', async ({ yak, page }) => {
        await yak.open('projects/thread', withoutProject());
        answerList(yak);
        yak.answer('POST', own, () => { yak.props.errors = { name: 'A project has this name already.' }; });

        await page.getByTestId('thread-project-add').click();
        await page.getByTestId('project-menu-row-make').click();

        await expect(page.getByTestId('project-name-error')).toHaveText('A project has this name already.');
        await expect(page.getByTestId('project-name')).toHaveValue('Pay with a saved card');
    });

    test('keeps a message as a decision after I changed its words', async ({ yak, page }) => {
        await yak.open('projects/thread');

        await page.getByTestId('keep-decision').click();
        await expect(page.getByTestId('keep-decision-text')).toHaveValue('A guest never sees a saved card.');
        await page.getByTestId('keep-decision-text').fill('Guests never see saved cards.');
        await page.getByTestId('keep-decision-save').click();

        const { body } = await yak.waitForSent('POST', '/projects/prjct001/decisions');
        expect(body).toMatchObject({ text: 'Guests never see saved cards.', thread: 'thread01' });
        expect(body.source).toBeTruthy();
    });

    test('offers no decision under the message of a teammate or without a project', async ({ yak, page }) => {
        await yak.open('projects/thread', withoutProject());

        await expect(page.getByText('A guest never sees a saved card.').first()).toBeVisible();
        await expect(page.getByTestId('keep-decision')).toHaveCount(0);
    });

    test('takes the last move back on its line', async ({ yak, page }) => {
        await yak.open('projects/thread');

        await page.getByTestId('thread-project-undo').click();
        await yak.waitForSent('POST', '/projects/moves/pmove001/undo');
    });

    test('says what it uses and gave, and shows both versions of a changed file', async ({ yak, page }) => {
        yak.answer('GET', '/projects/prjct001/files/pfxle001', ({ query }) => ({ body: `<p>Version ${query.version}</p>`, contentType: 'text/html' }));
        await yak.open('projects/thread');

        await expect(page.getByTestId('thread-project-uses')).toContainText('New version from Shorten the address step');
        await expect(page.getByTestId('thread-project-gave')).toContainText('Ready for the other threads');
        await page.getByTestId('thread-project-what-changed').click();
        const changed = page.getByTestId('project-file-changed');
        await expect(changed.locator('iframe').contentFrame().getByText('Version 2')).toBeVisible();
        await changed.getByRole('button', { name: 'The one this thread read' }).click();
        await expect(changed.locator('iframe').contentFrame().getByText('Version 1')).toBeVisible();
        await page.keyboard.press('Escape');

        await page.getByTestId('thread-project-read-now').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/messages')).body.message).toContain('checkout-sketch.html');
    });

    test('tries a file that did not open again', async ({ yak, page }) => {
        await yak.open('projects/thread', (props) => { props.project.uses![0] = { ...props.project.uses![0], hasFailed: true, hasNewVersion: false }; });

        await expect(page.getByTestId('thread-project-file-failed')).toContainText('The thread goes on without it.');
        await page.getByTestId('thread-project-file-retry').click();
        await yak.waitForSent('POST', `${own}/files/retry`);
    });

    test('shows a file that Claude gave the project, with a way to take it out', async ({ yak, page }) => {
        await yak.open('projects/thread');
        yak.append('action', { kind: 'project.file-added', actor: { id: null, name: 'Yak', firstName: 'Yak', initials: 'Y', avatarUrl: null, colour: null }, forPerson: null, text: 'notes.md', from: 'Checkout redesign' });

        await expect(page.getByTestId('project-file-added')).toContainText('Now in Checkout redesign');
        await page.getByTestId('project-file-take-out').click();
        await yak.waitForSent('DELETE', '/projects/prjct001/files/pfxle003');
    });

    test('asks the owner before a private thread follows its ticket', async ({ yak, page }) => {
        await yak.open('projects/thread', withoutProject({ question: { id: 'pmove002', projectName: 'Search', issueKey: 'ENG-214', byName: 'Priya' } }));

        await expect(page.getByTestId('thread-project-question')).toContainText('Move this private thread to Search? Priya moved ENG-214 there in Linear.');
        await page.getByTestId('thread-project-keep-private').click();
        expect((await yak.waitForSent('POST', '/projects/moves/pmove002/answer')).body).toMatchObject({ allow: false });
    });

    test('offers the Linear project that Yak does not have', async ({ yak, page }) => {
        await yak.open('projects/thread', withoutProject({ offer: { issueKey: 'ENG-214', name: 'Search' } }));

        await expect(page.getByTestId('thread-project-offer')).toContainText('ENG-214 is in Search in Linear.');
        await page.getByTestId('thread-project-use-linear').click();
        await yak.waitForSent('POST', `${own}/linear`);
    });
});
