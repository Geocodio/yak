import { expect, test, type Yak } from '../support/yak.ts';
import type { ActionRun } from '@/types/async';
import type { RepositoryAccess } from '@/types/repositories';

const connected: RepositoryAccess = { state: 'ready', login: 'jane-cooper', readAt: null, canConnect: true };

function run(kind: string, status: ActionRun['status'], over: Partial<ActionRun> = {}): Record<string, ActionRun> {
    return { [kind]: { id: 5, kind, status, message: null, result: null, startedAt: new Date(0).toISOString(), finishedAt: status === 'pending' ? null : new Date(0).toISOString(), ...over } };
}

const card = (yak: Yak) => yak.page.getByTestId('repository-access');

test.describe('somebody new', () => {
    test('is greeted by name and connects GitHub, and comes back to this page', async ({ yak }) => {
        await yak.open('home/connect');

        await expect(yak.page.getByRole('heading', { level: 1 })).toHaveText('Welcome to Yak, Jane');
        await expect(card(yak)).toHaveAttribute('data-view', 'connect');
        // The card says it, so no bar above the page says it again.
        await expect(yak.page.getByTestId('setup-bar')).toHaveCount(0);

        const [request] = await Promise.all([
            yak.page.waitForRequest((candidate) => candidate.url().includes('/settings/github/connect')),
            yak.page.getByTestId('access-connect').click(),
        ]);
        expect(new URL(request.url()).searchParams.get('return')).toBe('/');
    });

    test('can start without a repository', async ({ yak }) => {
        await yak.open('home/connect');
        await yak.page.getByTestId('access-without-repository').click();

        await expect(card(yak)).toHaveCount(0);
        await expect(yak.page.getByRole('heading', { level: 1 })).toHaveText('What should Yak do first?');
        await expect(yak.page.getByTestId('start-examples')).toHaveCount(0);
        await expect(yak.page.getByRole('textbox').first()).toBeEditable();
    });

    test('sees the repositories the moment the account is connected', async ({ yak }) => {
        await yak.open('home/connect', (props) => {
            props.userActionRuns = run('github.connect', 'pending', { message: 'Reading your GitHub account' });
        });
        await expect(card(yak)).toHaveAttribute('data-view', 'connecting');
        await expect(card(yak)).toContainText('Reading your GitHub account');
        await expect(yak.page.getByTestId('connect-github.connect')).toHaveCount(0);

        yak.props.repositoryAccess = connected;
        yak.props.setup.hasLinkedGitHub = true;
        yak.props.repos = [{ slug: 'acme/app', fullName: 'acme/app', name: 'app', setupStatus: 'ready', setupStep: null, setupFailure: null, isPublic: false, isVisibilityUnknown: false }];
        yak.props.welcome.hasRepository = true;
        yak.props.userActionRuns = run('github.connect', 'done', { result: { login: 'jane-cooper', repositories: 1 }, finishedAt: await yak.page.evaluate(() => new Date().toISOString()) });
        await yak.page.clock.runFor(16_000);

        await expect(card(yak)).toHaveCount(0);
        await expect(yak.page.getByTestId('connect-github.connect')).toContainText('your repository is ready');
        await expect(yak.page.getByRole('heading', { level: 1 })).toHaveText('What should Yak do first?');
    });
});

test.describe('what went wrong is said in the card', () => {
    const cases: [string, string, (props: Record<string, unknown>) => void, string][] = [
        ['cancelled on GitHub', 'cancelled', (props) => { props.errors = { github: 'error=access_denied' }; }, 'Yak saved nothing'],
        ['a sign-in that GitHub refused', 'failed', (props) => { props.userActionRuns = run('github.connect', 'failed', { message: 'GitHub did not accept the sign-in. Try again.' }); }, 'GitHub did not accept the sign-in. Nothing was saved.'],
        ['an account of somebody else', 'taken', (props) => { props.userActionRuns = run('github.connect', 'failed', { result: { taken: { name: 'Sam Lee', login: 'sam-lee' } } }); }, 'ask Sam to disconnect it'],
        ['a sign-in that nobody set up', 'sign_in_missing', (props) => { props.repositoryAccess = { ...connected, state: 'not_connected', login: null, canConnect: false }; }, 'An admin has to finish'],
        ['the Mac app', 'use_browser', (props) => { props.isDesktopSession = true; }, 'Open Yak in your browser'],
    ];

    for (const [name, view, change, text] of cases) {
        test(name, async ({ yak }) => {
            await yak.open('home/connect', change as never);

            await expect(card(yak)).toHaveAttribute('data-view', view);
            await expect(card(yak)).toContainText(text);
        });
    }
});

test.describe('a connected person without repositories', () => {
    test('asks GitHub again and gets an answer', async ({ yak }) => {
        await yak.open('home/connect', (props) => {
            props.repositoryAccess = connected;
            props.repos = [];
            props.welcome.hasRepository = false;
        });
        await expect(card(yak)).toHaveAttribute('data-view', 'empty');
        await expect(card(yak)).toContainText('jane-cooper');
        await expect(yak.page.getByTestId('access-add-repository')).toHaveAttribute('href', '/repos/create');

        yak.props.userActionRuns = run('repository-access.check', 'pending');
        await yak.page.getByTestId('access-check').click();
        await expect(yak.page.getByTestId('access-check')).toHaveText('Asking GitHub…');

        yak.props.userActionRuns = run('repository-access.check', 'done');
        await yak.page.clock.runFor(16_000);
        await expect(card(yak)).toContainText('GitHub gives jane-cooper no access');
    });

    for (const [state, text] of [['ready', 'GitHub does not answer. Try again in a moment.'], ['unreachable', 'Yak just asked again, and GitHub still does not answer.']] as const) {
        test(`hears that the check failed and can try again: ${state}`, async ({ yak }) => {
            await yak.open('home/connect', (props) => {
                props.repositoryAccess = { ...connected, state };
                props.repos = [];
                props.welcome.hasRepository = false;
                props.userActionRuns = run('repository-access.check', 'failed', { message: 'GitHub does not answer. Try again in a moment.' });
            });

            await expect(card(yak).getByRole('status')).toHaveText(text);
            await expect(yak.page.getByTestId('access-check')).toBeEnabled();
        });
    }

    test('waits for the first read, and hears when GitHub is away', async ({ yak }) => {
        await yak.open('home/connect', (props) => {
            props.repositoryAccess = { ...connected, state: 'reading' };
            props.repos = [];
        });
        await expect(card(yak)).toHaveAttribute('data-view', 'reading');

        yak.props.repositoryAccess = { ...connected, state: 'unreachable' };
        await yak.page.clock.runFor(16_000);
        await expect(card(yak)).toHaveAttribute('data-view', 'unreachable');
    });
});

test.describe('the repositories page', () => {
    test('shows what the person may do in each', async ({ yak }) => {
        await yak.open('repositories/index', (props) => {
            props.repositories[0].access = 'read';
            props.repositoryAccess = { ...connected, state: 'late', readAt: '2026-03-02T09:12:00Z' };
        });

        await expect(yak.page.getByTestId('repo-row-acme/api').getByText('Read', { exact: true })).toBeVisible();
        await expect(yak.page.getByTestId('access-late')).toContainText('9:12');
    });

    test('asks to connect in place of the list', async ({ yak }) => {
        await yak.open('repositories/index', (props) => {
            props.repositories = [];
            props.repositoryAccess = { ...connected, state: 'not_connected', login: null };
        });

        await expect(card(yak)).toHaveAttribute('data-view', 'connect');
        await expect(yak.page.getByRole('button', { name: 'Add repository' })).toHaveCount(0);
    });

    test('asks for a new sign-in when Yak cannot ask in their name any more', async ({ yak }) => {
        await yak.open('repositories/create', (props) => {
            props.catalog = { state: 'ready', repositories: [], error: null, onYakCount: 0, connect: 'reconnect' };
        });

        await expect(card(yak)).toHaveAttribute('data-view', 'reconnect');
    });

    test('sends the person to the browser for a new sign-in in the app, which cannot connect', async ({ yak }) => {
        await yak.open('repositories/create', (props) => {
            props.catalog = { state: 'ready', repositories: [], error: null, onYakCount: 0, connect: 'reconnect' };
            props.isDesktopSession = true;
        });

        await expect(card(yak)).toContainText('Open Yak in your browser');
        await expect(yak.page.getByTestId('access-connect')).toHaveCount(0);
    });
});

test('every other page has one line that asks to connect', async ({ yak }) => {
    await yak.open('changelog', (props) => {
        props.repositoryAccess = { ...connected, state: 'not_connected', login: null };
        props.setup.hasLinkedGitHub = false;
    });

    await expect(yak.page.getByTestId('setup-bar')).toHaveAttribute('data-state', 'github-connect');
    await expect(yak.page.getByTestId('setup-bar')).toContainText('Connect GitHub to see your repositories');
    await expect(yak.page.getByTestId('setup-bar-dismiss')).toHaveCount(0);
});
