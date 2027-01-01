import { expect, savedPage, test, type Yak } from '../support/yak.ts';

const filesTab = '/threads/thread01#panel=files';
const saved = savedPage('thread/files/editor');
const tree = saved.answers!['/threads/thread01/files?scope=repo&path='];
const file = saved.answers!['/threads/thread01/files/content?scope=repo&path=a.txt'];

/** The sandbox shows a tree with a.txt, and reading it gives its content. */
function serveFile(yak: Yak, content: Record<string, unknown> = file): void {
    yak.answer('GET', '/threads/thread01/files', { json: tree });
    yak.answer('GET', '/threads/thread01/files/content', { json: content });
}

async function openFile(page: import('playwright/test').Page): Promise<void> {
    await page.getByTestId('files-tree-item').click();
    await expect(page.getByTestId('file-editor')).toBeVisible();
}

const edit = async (page: import('playwright/test').Page) => {
    await page.locator('[data-testid="file-editor"] .cm-content').click();
    await page.keyboard.press('End');
    await page.keyboard.type('x');
    await expect(page.getByTestId('file-save-state')).toHaveText('Unsaved');
    await page.keyboard.press('ControlOrMeta+s');
};

test('opens a file and shows its language, its status bar and a close button for the tab', async ({ yak, page }) => {
    serveFile(yak);
    await yak.open('thread/files/editor', undefined, filesTab);
    await openFile(page);

    await expect(page.getByTestId('files-status-bar')).toBeVisible();
    await expect(page.getByTestId('file-language')).toHaveText('Plain text');
    await expect(page.getByTestId('file-tab-close')).toBeVisible();
    await expect(page.getByTestId('file-save-state')).toHaveText('Saved');
});

test('edits a file and saves it with Cmd+S, sending what it was opened with', async ({ yak, page }) => {
    serveFile(yak);
    yak.answer('PUT', '/threads/thread01/files/content', { json: { file: { ...file, content: 'oldx' } } });
    await yak.open('thread/files/editor', undefined, filesTab);
    await openFile(page);

    await edit(page);

    await expect(page.getByTestId('file-save-state')).toHaveText('Saved');
    expect((await yak.waitForSent('PUT', '/threads/thread01/files/content')).body).toEqual({ scope: 'repo', path: 'a.txt', content: 'oldx', base_sha256: file.sha256, overwrite: false });
});

test('tells the person that Claude is told about their edits while Claude works, and notes the edit after a save', async ({ yak, page }) => {
    serveFile(yak);
    yak.answer('PUT', '/threads/thread01/files/content', { json: { file: { ...file, content: 'oldx' } } });
    await yak.open('thread/files/editor', (props) => void (props.thread.runnerState = 'busy'), filesTab);
    await openFile(page);

    await expect(page.getByTestId('editor-working-notice')).toBeVisible();
    await expect(page.getByTestId('editor-told-line')).toContainText('Yak gets a note listing the files you save');
    await edit(page);
    await expect(page.getByTestId('editor-saved-note')).toContainText('Yak reads the change at its next step');

    await page.getByTestId('editor-notice-dismiss').click();
    await expect(page.getByTestId('editor-working-notice')).toHaveCount(0);
});

test('shows a conflict banner and a read-only compare after an external change', async ({ yak, page }) => {
    serveFile(yak);
    yak.answer('PUT', '/threads/thread01/files/content', { status: 409, json: { state: 'conflict', file: { ...file, content: 'changed by claude' } } });
    await yak.open('thread/files/editor', undefined, filesTab);
    await openFile(page);

    await edit(page);

    await expect(page.getByTestId('editor-conflict-banner')).toBeVisible();
    await expect(page.getByTestId('conflict-save-mine')).toHaveText('Save mine anyway');
    await page.getByTestId('conflict-compare-btn').click();
    await expect(page.getByTestId('conflict-compare-view')).toBeVisible();
    await expect(page.locator('[data-testid="conflict-compare-view"] .cm-content[contenteditable="true"]')).toHaveCount(0);
    await expect(page.locator('[data-testid="conflict-compare-view"] .cm-merge-revert')).toHaveCount(0);
});

test('keeps the edit and says so when the thread closed meanwhile', async ({ yak, page }) => {
    serveFile(yak);
    yak.answer('PUT', '/threads/thread01/files/content', { status: 409, json: { state: 'closed', message: 'This thread is closed.' } });
    await yak.open('thread/files/editor', undefined, filesTab);
    await openFile(page);

    await edit(page);

    await expect(page.getByTestId('editor-save-error')).toHaveText('This thread is closed.');
    await expect(page.getByTestId('file-save-state')).toHaveText('Unsaved');
});

const silent = { status: 503, json: { error: 'server_unreachable', message: 'The server of this sandbox does not answer. Try again in a minute.' } };

test('says in the tree that the server of the sandbox does not answer, also when the sandbox was waking before', async ({ yak, page }) => {
    let isSilent = false;
    yak.answer('GET', '/threads/thread01/files', () => (isSilent ? silent : { status: 409, json: { state: 'waking' } }));
    await yak.open('thread/files/editor', undefined, filesTab);
    await expect(page.getByTestId('files-state-waking')).toBeVisible();

    // The thread changes and the tree reads itself again. A click on a scope would clear the waking state first.
    isSilent = true;
    yak.props.thread.blockedReason = 'server_unreachable';
    yak.append('thread', { status: 'open', sandboxState: 'stopped', runnerState: 'none', blockedReason: 'server_unreachable', showKey: 'server-gone' });

    await expect(page.getByTestId('files-tree')).toContainText(silent.json.message);
    await expect(page.getByTestId('files-state-waking')).toHaveCount(0);
});

test('reads the tree again by itself when the server of the sandbox is back', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/files', silent);
    await yak.open('thread/files/editor', (props) => {
        props.thread.blockedReason = 'server_unreachable';
    }, filesTab);
    await expect(page.getByTestId('files-tree')).toContainText(silent.json.message);

    serveFile(yak);
    yak.props.thread.blockedReason = null;
    yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'server-back' });

    await expect(page.getByTestId('files-tree-item')).toBeVisible();
    await expect(page.getByTestId('files-tree')).not.toContainText(silent.json.message);
});

test('says that a file did not open because the server of the sandbox does not answer, until it opens', async ({ yak, page }) => {
    serveFile(yak);
    yak.answer('GET', '/threads/thread01/files/content', silent);
    await yak.open('thread/files/editor', undefined, filesTab);

    await page.getByTestId('files-tree-item').click();
    await expect(page.getByTestId('files-open-error')).toHaveText(silent.json.message);

    serveFile(yak);
    await openFile(page);
    await expect(page.getByTestId('files-open-error')).toHaveCount(0);
});

test('names the file and the real limit when a file is too large', async ({ yak, page }) => {
    serveFile(yak, { ...file, isTooLarge: true, size: 2_000_000, content: null });
    await yak.open('thread/files/editor', undefined, filesTab);

    await page.getByTestId('files-tree-item').click();

    await expect(page.getByTestId('files-state-too_large')).toContainText('a.txt is');
    await expect(page.getByTestId('files-state-too_large')).toContainText('up to 1 MB');
    await expect(page.getByTestId('files-open-in-terminal')).toBeVisible();
});

test('shows the empty state with a docs link before a file is opened', async ({ yak, page }) => {
    serveFile(yak);
    await yak.open('thread/files/editor', undefined, filesTab);

    await expect(page.getByTestId('files-tree-item')).toBeVisible();
    await expect(page.getByTestId('files-empty')).toBeVisible();
    await expect(page.getByTestId('files-docs-link')).toBeVisible();
});

test('tags the repository folder in the sandbox scope', async ({ yak, page }) => {
    serveFile(yak);
    const folder = (name: string, path: string) => ({ ...tree, root: '/', entries: [{ name, path, isDirectory: true, isWritable: true, size: 0 }] });
    yak.answer('GET', '/threads/thread01/files', ({ query }) => ({ json: query.scope !== 'sandbox' ? tree : query.path === '' ? folder('workspace', '/workspace') : folder('app', '/workspace/app') }));
    await yak.open('thread/files/editor', undefined, filesTab);
    await page.getByTestId('files-scope-sandbox').click();

    await page.getByTestId('files-tree-item').click();
    await expect(page.getByTestId('files-tree-item')).toHaveCount(2);
    await expect(page.getByTestId('files-repo-tag')).toHaveText('Repository');
});

test('links a shared HTML file in Files to its rendered view in Preview', async ({ yak, page }) => {
    const board = savedPage('thread/files/shared-files').props.sharedFiles[0];
    const path = '.yak-artifacts/shared/board.html';
    yak.answer('GET', '/threads/thread01/files', { json: { ...tree, entries: [{ name: 'board.html', path, isDirectory: false, isWritable: true, size: 20 }] } });
    yak.answer('GET', '/threads/thread01/files/content', { json: { ...file, path } });
    yak.answer('GET', '/files/*/raw', { body: '<p>Board</p>', contentType: 'text/html' });
    await yak.open('thread/files/editor', (props) => void (props.sharedFiles = [board]), filesTab);
    await openFile(page);

    await page.getByTestId('files-view-open-preview').click();

    await expect(page.getByTestId('shared-file-view')).toBeVisible();
});

test('shows why a folder cannot be opened instead of a failed request', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/files', { status: 403, json: { state: 'locked', title: "This folder can't be opened", message: 'Yak keeps GitHub sign-ins here.' } });
    await yak.open('thread/files/editor', undefined, filesTab);

    await expect(page.getByTestId('files-locked')).toContainText("This folder can't be opened");
    await expect(page.getByTestId('files-locked')).toContainText('Yak keeps GitHub sign-ins here.');
});

test('says that the sandbox is being created, and shows the files once it runs', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/files', { status: 409, json: { state: 'not_created', waitingForSlot: false } });
    await yak.open('thread/files/editor', (props) => void (props.thread.sandboxState = 'none'), filesTab);

    await expect(page.getByTestId('files-state-not_created')).toContainText('Creating the sandbox');
    await expect(page.getByText('The sandbox was removed')).toHaveCount(0);

    serveFile(yak);
    (yak.props.thread as { sandboxState: string }).sandboxState = 'running';
    yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'busy', blockedReason: null, showKey: 'sandbox-created' });

    await expect(page.getByTestId('files-tree-item')).toBeVisible();
});

test('offers a new try once the creation failed, and never calls that sandbox removed', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/files', { status: 409, json: { state: 'not_created', waitingForSlot: false } });
    await yak.open('thread/files/editor', (props) => void (props.thread.sandboxState = 'none'), filesTab);
    await expect(page.getByTestId('files-state-not_created')).toBeVisible();

    // Only the reason of the block changes: there was no sandbox before, and there is none now.
    yak.answer('GET', '/threads/thread01/files', { status: 409, json: { state: 'destroyed', canRestore: true } });
    (yak.props.thread as { blockedReason: string }).blockedReason = 'restore_failed';
    yak.append('thread', { status: 'open', sandboxState: 'none', runnerState: 'none', blockedReason: 'restore_failed', showKey: 'sandbox-failed' });

    await expect(page.getByTestId('files-state-destroyed')).toContainText('The sandbox could not be created');
    await expect(page.getByTestId('files-restore')).toHaveText('Try again');
    await expect(page.getByText('The sandbox was removed')).toHaveCount(0);
});
