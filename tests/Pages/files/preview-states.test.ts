import { expect, test } from '../support/yak.ts';
import { appOrigin, previewTab } from './helpers.ts';

type Preview = { state: string; url: string | null; port: number | null; coldStartCommand: string | null; teleportCommand: string | null; setup: { intent: string | null; isRunning: boolean; endedWithoutManifest: boolean }; targets: Array<{ state: string; url: string | null }> };
type Props = { thread: { preview: Preview }; appNotes?: unknown };

/** The Preview tab of the thread with its preview in this state, as the server describes it. The app is plain here: no notes on it. */
const inState = (state: string, change: (preview: Preview) => void = () => undefined) => (props: Props): void => {
    props.thread.preview.state = state;
    props.thread.preview.targets[0].state = state;
    delete props.appNotes;
    change(props.thread.preview);
};

test('shows the waking state while the sandbox resumes', async ({ yak, page }) => {
    await yak.open('thread/files/editor', inState('waking_sandbox'), previewTab);

    await expect(page.getByTestId('preview-panel')).toBeVisible();
    await expect(page.getByTestId('preview-progress')).toBeVisible();
    await expect(page.getByTestId('preview-progress-current')).toHaveText('Waking the sandbox');
    await expect(page.getByTestId('preview-log')).toHaveCount(0);
    await expect(page.getByTestId('preview-frame')).toHaveCount(0);
});

test('shows a starting dev server with its command and live output', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'starting_dev_server', steps: [], log: ['vite ready in 812 ms', 'optimizing dependencies'], error: null, url: null } });
    await yak.open('thread/files/editor', inState('starting_dev_server', (preview) => void (preview.coldStartCommand = 'npm run dev')), previewTab);

    await expect(page.getByTestId('preview-log')).toContainText('$ npm run dev');
    await expect(page.getByTestId('preview-log')).toContainText('optimizing dependencies');
});

test('follows a sandbox that is still being created until the app opens', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'not_created', steps: [], log: [], error: null, url: null } });
    yak.answer('GET', `${appOrigin}/`, { body: '<p>App</p>', contentType: 'text/html' });
    await yak.open('thread/files/editor', inState('not_created'), previewTab);

    await expect(page.getByTestId('preview-progress-current')).toHaveText('Creating the sandbox');
    await expect(page.getByText('The sandbox was removed')).toHaveCount(0);
    expect(yak.sentTo('POST', '/threads/thread01/preview/warm')).toHaveLength(0);

    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'ready', steps: [], log: [], error: null, url: `${appOrigin}/` } });
    await page.clock.fastForward(2000);

    await expect(page.getByTestId('preview-frame')).toHaveAttribute('src', `${appOrigin}/`);
});

test('says that a sandbox waits when nothing runs in the thread', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'not_started', steps: [], log: [], error: null, url: null } });
    await yak.open('thread/files/editor', inState('not_started'), previewTab);

    await expect(page.getByTestId('preview-progress-current')).toHaveText('Waiting to create the sandbox');
});

test('offers a new try for a sandbox that could not be created', async ({ yak, page }) => {
    yak.answer('POST', '/threads/thread01/preview/restore', { json: {} });
    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'create_failed', steps: [], log: [], error: null, url: null, isRestoring: true } });
    await yak.open('thread/files/editor', inState('create_failed', (preview) => void Object.assign(preview.targets[0], { canRestore: true })), previewTab);

    await expect(page.getByText('The sandbox could not be created')).toBeVisible();
    await page.getByTestId('preview-restore').click();
    await yak.waitForSent('POST', '/threads/thread01/preview/restore');
    await expect(page.getByTestId('preview-restore')).toBeDisabled();

    // The new try failed as well: the button comes back.
    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'create_failed', steps: [], log: [], error: null, url: null, isRestoring: false } });
    await page.clock.fastForward(4000);
    await expect(page.getByTestId('preview-restore')).toBeEnabled();
});

test('keeps trying while the first answers after Try again still say that the sandbox could not be created', async ({ yak, page }) => {
    const failed = { state: 'create_failed', steps: [], log: [], error: null, url: null };
    yak.answer('POST', '/threads/thread01/preview/restore', { json: {} });
    yak.answer('GET', '/threads/thread01/preview/status', { json: { ...failed, isRestoring: true } });
    await yak.open('thread/files/editor', inState('create_failed', (preview) => void Object.assign(preview.targets[0], { canRestore: true })), previewTab);

    await page.getByTestId('preview-restore').click();
    await yak.waitForSent('POST', '/threads/thread01/preview/restore');
    const asked = yak.sentTo('GET', '/threads/thread01/preview/status').length;
    await page.clock.fastForward(2000);
    await expect.poll(() => yak.sentTo('GET', '/threads/thread01/preview/status').length).toBeGreaterThan(asked);
    await expect(page.getByTestId('preview-restore')).toBeDisabled();

    yak.answer('GET', '/threads/thread01/preview/status', { json: { ...failed, state: 'starting_dev_server', isRestoring: true } });
    await page.clock.fastForward(2000);
    await expect(page.getByTestId('preview-progress-current')).toHaveText('Starting the dev server');
});

test('follows a new try that somebody started outside the Preview tab', async ({ yak, page }) => {
    const answer = { steps: [], log: [], error: null, isRestoring: false };
    yak.answer('GET', '/threads/thread01/preview/status', { json: { ...answer, state: 'create_failed', url: null } });
    yak.answer('GET', `${appOrigin}/`, { body: '<p>App</p>', contentType: 'text/html' });
    await yak.open('thread/files/editor', inState('create_failed'), previewTab);
    await expect(page.getByText('The sandbox could not be created')).toBeVisible();

    yak.answer('GET', '/threads/thread01/preview/status', { json: { ...answer, state: 'ready', url: `${appOrigin}/` } });
    await page.clock.fastForward(2000);

    await expect(page.getByTestId('preview-frame')).toHaveAttribute('src', `${appOrigin}/`);
});

test('goes from a starting dev server to a ready preview when the status says so', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'starting_dev_server', steps: [], log: [], error: null, url: null } });
    await yak.open('thread/files/editor', inState('starting_dev_server'), previewTab);
    await expect(page.getByTestId('preview-progress')).toBeVisible();
    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'ready', steps: [], log: [], error: null, url: `${appOrigin}/` } });
    yak.answer('GET', `${appOrigin}/`, { body: '<p>App</p>', contentType: 'text/html' });

    await page.clock.fastForward(2000);

    await expect(page.getByTestId('preview-frame')).toHaveAttribute('src', `${appOrigin}/`);
    await expect(page.getByTestId('preview-host')).toHaveText('t-acmeapp01.yak.example.com');
    await expect(page.getByTestId('preview-progress')).toHaveCount(0);
});

test('offers retry, ask Claude and the manifest for a failing preview', async ({ yak, page }) => {
    await yak.open('thread/files/editor', inState('failing', (preview) => ((preview.port = 3000), (preview.coldStartCommand = 'npm run dev'))), previewTab);

    await expect(page.getByText('The app did not answer on port 3000')).toBeVisible();
    await expect(page.getByTestId('preview-retry')).toBeVisible();
    await expect(page.getByTestId('preview-ask-claude')).toBeVisible();
    await expect(page.getByTestId('preview-edit-manifest')).toBeVisible();
});

test('shows the sample file for a repository without a manifest', async ({ yak, page }) => {
    await yak.open('thread/files/editor', inState('no_manifest'), previewTab);

    await expect(page.getByText('Tell Yak how to run this app')).toBeVisible();
    await expect(page.getByTestId('preview-sample-manifest')).toBeVisible();
    await expect(page.getByTestId('preview-ask-claude-add')).toBeVisible();
});

test('explains teleport for a thread on your computer', async ({ yak, page }) => {
    await yak.open('thread/files/editor', inState('local_machine', (preview) => void (preview.teleportCommand = 'yak teleport thread01')), previewTab);

    await expect(page.getByText('This thread runs on your computer')).toBeVisible();
    await expect(page.getByText('How teleport works')).toBeVisible();
});

test('shows progress and a way to the conversation while Claude sets up the preview', async ({ yak, page }) => {
    await yak.open('thread/files/editor', inState('no_manifest', (preview) => void (preview.setup = { intent: 'add_preview_manifest', isRunning: true, endedWithoutManifest: false })), previewTab);

    await expect(page.getByText('Yak is setting up the preview')).toBeVisible();
    await expect(page.getByTestId('preview-show-conversation')).toBeVisible();
    await expect(page.getByTestId('preview-ask-claude-add')).toHaveCount(0);
});

test('lets you ask again after a setup turn that ended without a manifest', async ({ yak, page }) => {
    await yak.open('thread/files/editor', inState('no_manifest', (preview) => void (preview.setup = { intent: 'add_preview_manifest', isRunning: false, endedWithoutManifest: true })), previewTab);

    await expect(page.getByText('Yak did not finish the preview file')).toBeVisible();
    await expect(page.getByTestId('preview-ask-claude-add')).toBeVisible();
    await expect(page.getByTestId('preview-show-conversation')).toBeVisible();
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('shows the host of a ready preview, and a Live pill after a reload', async ({ yak, page }) => {
        yak.answer('GET', `${appOrigin}/`, { body: '<p>App</p>', contentType: 'text/html' });
        await yak.open('thread/files/editor', inState('ready', (preview) => void (preview.targets[0].url = `${appOrigin}/`)), '/threads/thread01');
        await page.getByTestId('thread-phone-tab-preview').click();

        await expect(page.getByTestId('preview-host')).toBeVisible();
        await expect(page.getByTestId('preview-live-pill')).toHaveCount(0);

        await page.getByTestId('preview-reload').click();
        await expect(page.getByTestId('preview-live-pill')).toBeVisible();
        await page.clock.fastForward(4000);
        await expect(page.getByTestId('preview-live-pill')).toHaveCount(0);
    });
});

