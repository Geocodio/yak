import type { Page } from 'playwright/test';
import type { IdeaBuild } from '../../../resources/js/types/threads.ts';
import { pngBase64 } from '../composer/helpers.ts';
import { expect, savedPage, test, type PropsOf, type Yak } from '../support/yak.ts';

/* What a person does on the screen of an idea. The server is `ideas/thread-with-page`. */
const withPage = 'ideas/thread-with-page';
const invoices = 'DARKINVOICESHTML0000000000';
const request = '# Dark invoices\n\nNeeds acme/app.';
const create = '/threads/dream011/linear-issues/create';

const composer = (page: Page) => page.getByTestId('thread-composer-input');
const row = (page: Page, name: string) => page.locator(`[data-testid="idea-row-item"][data-file-name="${name}"]`);

async function open(yak: Yak, change?: (props: PropsOf<typeof withPage>) => void, text = request, name = withPage): Promise<void> {
    yak.answer('GET', '/files/*/raw', ({ path, query }) => (path.includes('BUILDAPI') || path.includes('BUILDSITE')
        ? { body: path.includes('BUILDAPI') ? 'The API' : 'The site', contentType: 'text/plain' }
        : path.includes('BUILDMD')
        ? { body: text, contentType: 'text/plain' }
        : { body: `<!doctype html><title>x</title><h1>${path.split('/')[2]} ${query.version ?? ''}</h1>`, contentType: 'text/html' }));
    await yak.open(name, change);
    await expect(page(yak).getByTestId('thread-title')).toBeVisible();
}

const page = (yak: Yak): Page => yak.page;
const canCreate = (props: PropsOf<typeof withPage>) => {
    props.familyLinearIssues.canCreate = true;
};
const without = (name: string) => (props: PropsOf<typeof withPage>) => {
    props.sharedFiles = props.sharedFiles.filter((file: { name: string }) => file.name !== name);
};
const twoRequests = (props: PropsOf<typeof withPage>) => {
    const first = props.sharedFiles.find((file: { name: string }) => file.name === 'build.md')!;
    props.sharedFiles = [...props.sharedFiles.filter((file: unknown) => file !== first), { ...first, id: 'BUILDAPI', name: 'build-api.md' }, { ...first, id: 'BUILDSITE', name: 'build-site.md' }];
};
const build = (change: Partial<IdeaBuild> = {}): IdeaBuild => ({ key: '7', id: 'build007', title: 'Dark invoices API', text: 'Working', tone: 'info', request: 'build.md', isOver: false, ...change });
const reply = (yak: Yak, html: string) => yak.append('entry', { role: 'assistant', messageId: 'reply-1', blocks: [{ type: 'text', text: 'reply', html }] });

test.describe('with room for both', () => {
    test.use({ viewport: { width: 1440, height: 900 } });

    test('the row shows an app only while there is one that opens, and says how it stands', async ({ yak, page }) => {
        const url = 'https://t-abc.yak.example.com/';
        const target = (threadId: string, title: string, state: string) => ({ threadId, title, kind: 'general', url, state, canRestore: false, apps: [{ name: 'default', url, path: '/', isDefault: true, hasApi: false }] });
        const readsOnly = (props: PropsOf<typeof withPage>) => {
            props.thread.repositories = [{ repo: 'acme/app', role: 'context' }];
            props.thread.preview.targets.push(target('build001', 'A build without an app', 'no_manifest'), target('build002', 'A closed build', 'closed'));
        };
        await open(yak, readsOnly);
        await expect(row(page, 'dark-invoices.html')).toBeVisible();
        await expect(page.getByTestId('idea-row-app')).toHaveCount(0);

        await open(yak, (props) => {
            readsOnly(props);
            props.thread.preview.targets[0] = target('dream011', 'Dark invoices', 'sandbox_asleep');
            props.thread.preview.targets.push(target('build003', 'Invoices in the app', 'ready'));
        });
        const apps = page.getByTestId('idea-row-app');
        await expect(apps).toHaveText(['Sleeping appDark invoices', 'Running appInvoices in the app']);

        // Opening the one that sleeps wakes it, and the row says so once it runs.
        yak.answer('GET', '/threads/dream011/preview/status', { json: { state: 'ready', url, log: [], error: null } });
        await apps.first().getByRole('button').click();
        await yak.waitForSent('POST', '/threads/dream011/preview/warm');
        await expect(apps.first()).toHaveText('Running appDark invoices');
    });

    for (const [name, files] of [['a page', ['dark-invoices.html']], ['only a picture', ['sketch.png']], ['no file', []]] as const) {
        test(`with ${name}, the removed app of a build waits in the row and offers its restore`, async ({ yak, page }) => {
            const removed = (threadId: string, title: string) => ({ threadId, title, kind: 'implement', url: null, state: 'destroyed', canRestore: true, apps: [{ name: 'default', url: null, path: '/', isDefault: true, hasApi: false }] });
            await open(yak, (props) => {
                props.sharedFiles = files.map((file) => ({ ...props.sharedFiles.find((shared: { name: string }) => shared.name === 'dark-invoices.html'), name: file, kind: file.endsWith('.png') ? 'image' : 'report' }));
                props.thread.preview.targets = [removed('dream011', 'Dark invoices'), removed('build001', 'Invoices in the app')];
            });
            const apps = page.getByTestId('idea-row-app');
            await expect(apps).toHaveText(['Removed appInvoices in the app']);
            // It never shows by itself in place of the picture.
            await expect(name === 'a page' ? page.getByTestId('shared-file-bar') : page.getByText('No picture yet')).toBeVisible();
            await expect(page.getByTestId('preview-restore')).toHaveCount(0);

            await apps.getByRole('button').click();
            await expect(apps).toHaveText(['Removed appInvoices in the app']);
            await page.getByTestId('preview-restore').click();
            await yak.waitForSent('POST', '/threads/build001/preview/restore');
        });
    }

    test('an idea with only a picture and no app has no app in its row', async ({ yak, page }) => {
        await open(yak, (props) => {
            props.sharedFiles = [{ ...props.sharedFiles[0], name: 'sketch.png', kind: 'image' }];
        });
        await expect(page.getByTestId('everything-so-far')).toBeVisible();
        await expect(page.getByTestId('idea-row-app')).toHaveCount(0);
    });

    test('the thread list stays open or folded on an idea, as the person left it', async ({ yak, page }) => {
        const panel = page.getByTestId('sidebar-panel');
        const choice = () => page.evaluate(() => window.localStorage.getItem('yak:shell-collapsed'));
        await open(yak);
        await expect(panel).not.toHaveAttribute('aria-hidden', 'true');
        await expect(page.getByTestId('rail-ideas')).toHaveAttribute('aria-current', 'page');
        await expect(page.getByTestId('rail-threads')).not.toHaveAttribute('aria-current', 'true');
        await expect(page.getByTestId('thread-row-dream011').locator('[aria-current="page"]')).toHaveCount(1);
        expect(await choice()).toBeNull();

        await page.getByTestId('rail-threads').click();
        await expect(panel).toHaveAttribute('aria-hidden', 'true');
        await expect(page.getByTestId('rail-ideas')).toHaveAttribute('aria-current', 'page');
        await page.reload();
        await expect(page.getByTestId('thread-title')).toBeVisible();
        await expect(panel).toHaveAttribute('aria-hidden', 'true');

        await page.keyboard.press('[');
        await expect(panel).not.toHaveAttribute('aria-hidden', 'true');
        await page.keyboard.press('[');
        await page.getByTestId('show-threads').click();
        await expect(panel).not.toHaveAttribute('aria-hidden', 'true');
        await expect(page.getByTestId('rail-ideas')).toHaveAttribute('aria-current', 'page');
    });

    test('below 1440 px the list folds for the picture, and the rail opens it', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1200, height: 800 });
        await open(yak);
        const panel = page.getByTestId('sidebar-panel');
        await expect(panel).toHaveAttribute('aria-hidden', 'true');
        await page.getByTestId('show-threads').click();
        await expect(panel).not.toHaveAttribute('aria-hidden', 'true');
        await expect(page.getByTestId('rail-ideas')).toHaveAttribute('aria-current', 'page');
    });

    test('the ways on show only once there is a page', async ({ yak, page }) => {
        await open(yak, undefined, request, 'ideas/thread');
        await expect(page.getByTestId('idea-rest')).toBeVisible();
        await expect(page.getByTestId('idea-ticket')).toHaveCount(0);
        await expect(page.getByTestId('idea-build')).toHaveCount(0);

        await page.goto('about:blank');
        await open(yak);
        await expect(page.getByTestId('idea-ticket')).toBeVisible();
        await expect(page.getByTestId('idea-build')).toBeVisible();
        await expect(page.getByTestId('idea-back')).toHaveAttribute('href', '/ideas');
        await expect(page.getByTestId('notes-hint')).toContainText('Turn on Point at something');
    });

    test('the picture can take the whole page, and the talk comes back with one arrow', async ({ yak, page }) => {
        // Without motion the arrow is at its place at once, so a click cannot land where it was.
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await open(yak);
        await page.getByTestId('thread-dock-hide-thread').click();
        await expect(page.getByTestId('thread-conversation')).toHaveAttribute('inert');
        await expect(page.getByTestId('thread-dock-show-thread')).toBeFocused();
        await page.getByTestId('thread-dock-show-thread').click();
        await expect(page.getByTestId('thread-conversation')).not.toHaveAttribute('inert');
        await expect(page.getByTestId('thread-dock-close')).toBeFocused();

        await page.getByTestId('thread-dock-hide-thread').click();
        await expect(page.getByTestId('thread-conversation')).toHaveAttribute('inert');
        await page.keyboard.press('g');
        await page.keyboard.press('c');
        await expect(page.getByTestId('thread-conversation')).not.toHaveAttribute('inert');
    });

    for (const [name, saved] of [['a picture', withPage], ['no picture yet', 'ideas/thread']] as const) {
        test(`with ${name}, the talk can take the whole page, and an arrow at the right edge brings the picture back`, async ({ yak, page }) => {
            await page.emulateMedia({ reducedMotion: 'reduce' });
            await open(yak, undefined, request, saved);
            const showPicture = page.getByTestId('thread-dock-show-picture');
            await expect(page.getByTestId('thread-dock')).toHaveAttribute('data-open', 'true');
            await expect(showPicture).toHaveCount(0);

            await page.getByTestId('thread-dock-close').click();
            await expect(showPicture).toBeFocused();
            await expect(page.getByTestId('thread-dock')).toHaveCount(0);
            await expect(showPicture).toBeFocused();
            await expect(page.getByTestId('thread-dock-new-picture')).toHaveCount(0);

            await showPicture.click();
            await expect(page.getByTestId('thread-dock')).toHaveAttribute('data-open', 'true');
            await expect(page.getByTestId('thread-dock-close')).toBeFocused();
            await expect(showPicture).toHaveCount(0);
        });
    }

    test('the newest row stands clear of the fade above a pinned question', async ({ yak, page }) => {
        const { props: asking } = savedPage('thread/questions/live');
        await open(yak, (props) => {
            props.question = asking.question;
        });
        const footer = page.locator('.thread-footer-pinned');
        const newest = page.getByTestId('idea-page-line').last();
        await expect(footer).toBeVisible();
        // The fade is 20 px high.
        await expect.poll(async () => Math.round((await footer.boundingBox())!.y - (await newest.boundingBox())!.y - (await newest.boundingBox())!.height)).toBe(20);
    });

    test('a new version leaves a closed picture closed, and marks the arrow until it shows', async ({ yak, page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await open(yak);
        await expect(page.getByTestId('shared-file-view')).toHaveAttribute('data-file-id', invoices);
        await page.getByTestId('thread-dock-close').click();
        await expect(page.getByTestId('thread-dock')).toHaveCount(0);

        const versions = yak.props.sharedFiles.find((file: { id: string }) => file.id === invoices).versions;
        versions.push({ ...versions.at(-1), version: versions.at(-1).version + 1, createdAt: new Date(Date.parse(versions.at(-1).createdAt) + 60_000).toISOString() });
        yak.append('entry', { role: 'assistant', messageId: 'reply-2', blocks: [{ type: 'text', text: 'Done', html: '<p>Done</p>' }] });
        await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
        await page.clock.runFor(30_000);
        await expect(page.getByTestId('thread-dock-new-picture')).toBeVisible();
        await expect(page.getByTestId('thread-dock')).toHaveCount(0);

        await page.getByRole('button', { name: 'Show picture, there is a new one' }).click();
        await expect(page.getByTestId('shared-file-view')).toHaveAttribute('data-file-id', invoices);
        await page.getByTestId('thread-dock-close').click();
        await expect(page.getByTestId('thread-dock-show-picture')).toBeVisible();
        await expect(page.getByTestId('thread-dock-new-picture')).toHaveCount(0);
    });

    test('a short line in the talk opens its version, and Before and after puts it beside the one before', async ({ yak, page }) => {
        await open(yak);
        const line = page.locator('[data-testid="idea-page-line"][data-file-name="dark-invoices.html"]');
        await expect(line).toHaveText(['One invoice, two themes, version 1', 'One invoice, two themes, version 2']);
        // The cards and the "Updated" row of other threads never show beside the lines.
        await expect(page.getByTestId('thread-shared-files')).toHaveCount(0);
        await expect(page.getByTestId('shared-file-update')).toHaveCount(0);
        await page.getByTestId('before-and-after-toggle').click();
        await expect(page.getByTestId('before-and-after').locator('figcaption')).toHaveText(['Before, version 1', 'After, version 2']);

        await line.first().getByRole('button').click();
        await expect(page.getByTestId('shared-file-view')).toHaveAttribute('data-file-id', invoices);
        await expect(page.frameLocator('[data-testid="output-frame"]').getByRole('heading')).toHaveText(`${invoices} 1`);
        // Version 1 has nothing before it.
        await expect(page.getByTestId('before-and-after-toggle')).toHaveCount(0);

        // Picked in the row, it shows its newest version again, also when it came from another page.
        const frame = page.getByTestId('output-frame');
        // The Mac app finds the frame by this name.
        await expect(frame).toHaveAttribute('name', 'yak-idea-page');
        await row(page, 'dark-invoices.html').getByRole('button').click();
        await expect(frame).toHaveAttribute('title', 'One invoice, two themes, version 2');
        await line.first().getByRole('button').click();
        await expect(frame).toHaveAttribute('title', 'One invoice, two themes, version 1');
        await row(page, 'first-sketch.html').getByRole('button').click();
        await expect(page.getByTestId('shared-file-view')).not.toHaveAttribute('data-file-id', invoices);
        await row(page, 'dark-invoices.html').getByRole('button').click();
        await expect(frame).toHaveAttribute('title', 'One invoice, two themes, version 2');
    });

    test('the line of an image opens that version over the page, and the line of a zip downloads it', async ({ yak, page }) => {
        await page.route('**/files/CHART**', (route) => route.fulfill({ body: Buffer.from(pngBase64, 'base64'), contentType: 'image/png' }));
        await open(yak, (idea) => {
            const sketch = idea.sharedFiles.find((file: { name: string }) => file.name === 'first-sketch.html')!;
            const saved = { ...idea.sharedFiles.find((file: { id: string }) => file.id === invoices)!.versions[0], version: 2 };
            idea.sharedFiles.push(
                { ...sketch, id: 'CHART', name: 'chart.png', kind: 'image', url: '/files/CHART', page: undefined, keptFromVersion: 1, versions: [saved] },
                { ...sketch, id: 'IMAGES', name: 'images.zip', kind: 'file', url: '/files/IMAGES', page: undefined, versions: [] },
            );
        });
        const line = (name: string) => page.locator(`[data-testid="idea-page-line"][data-file-name="${name}"]`);
        const shown = await page.getByTestId('shared-file-view').getAttribute('data-file-id');

        await expect(line('images.zip').getByRole('link')).toHaveAttribute('download', 'images.zip');
        await expect(line('images.zip').getByRole('link')).toHaveAttribute('href', '/files/IMAGES');
        await line('chart.png').first().getByRole('button').click();
        await expect(page.getByRole('dialog').locator('img')).toHaveAttribute('src', /\/files\/CHART\/raw\?version=1$/);
        await expect(page.getByTestId('shared-file-view')).toHaveAttribute('data-file-id', shown!);
        await page.keyboard.press('Escape');
        await line('chart.png').last().getByRole('button').click();
        await expect(page.getByRole('dialog').locator('img')).toHaveAttribute('src', '/files/CHART');
    });

    test('the row names every page in plain words and runs none of their scripts', async ({ yak, page }) => {
        await open(yak);
        await expect(page.getByTestId('idea-row-item').getByRole('button')).toHaveText([/Where we are.*1 decided, 1 open/, /First sketch.*1 version/, /One invoice, two themes.*2 versions/, /The request/]);
        const frame = row(page, 'dark-invoices.html').locator('iframe');
        await expect(frame).toHaveAttribute('sandbox', '');
        await expect(frame).toHaveAttribute('tabindex', '-1');
    });

    test('Where we are shows four parts, and Answer starts a message', async ({ yak, page }) => {
        await open(yak);
        await row(page, 'where-are-we.html').getByRole('button').click();
        await expect(page.getByTestId('where-decided')).toContainText('The invoice follows the theme of the reader (Jane)');
        await expect(page.getByTestId('where-tested')).toContainText('Nothing is tested yet.');
        await expect(page.getByTestId('where-looked').getByRole('link')).toHaveAttribute('href', 'https://example.com/print');

        await page.getByRole('button', { name: 'Answer: What does a printed invoice look like?' }).click();
        await expect(composer(page)).toHaveValue(/What does a printed invoice look like\?/);
        expect(yak.sentTo('POST', '/threads/dream011/messages')).toHaveLength(0);
    });

    test('a next move goes into the message box and is not sent', async ({ yak, page }) => {
        await open(yak, (props) => {
            Object.assign(props.messages[0], { state: 'read', readAfterSequence: 0 });
        });
        await expect(composer(page)).toHaveAttribute('placeholder', 'Say anything about this idea');
        await expect(page.getByTestId('idea-suggestions')).toHaveCount(0);
        reply(yak, '<p>Here is version 2.</p>\n<p>Next:</p>\n<ul>\n<li>Show it on a phone</li>\n<li>Try a large customer</li>\n</ul>\n');

        await expect(page.getByTestId('idea-suggestions').getByRole('button')).toHaveText(['Show it on a phone', 'Try a large customer']);
        await expect(page.getByText('Next:', { exact: true })).toHaveCount(0);
        await page.getByRole('button', { name: 'Show it on a phone' }).click();
        await expect(composer(page)).toHaveValue('Show it on a phone');
        expect(yak.sentTo('POST', '/threads/dream011/messages')).toHaveLength(0);
    });

    test('the ticket is made from the text that the person has read', async ({ yak, page }) => {
        await open(yak, canCreate);
        await page.getByTestId('idea-ticket').click();
        await expect(page.getByTestId('idea-text')).toHaveText(request);
        expect(yak.sentTo('POST', create)).toHaveLength(0);

        yak.answer('POST', create, () => {
            yak.props.idea.tickets = { 'build.md': 'running' };
            yak.props.composer.state = 'working';
        });
        await page.getByTestId('idea-create-ticket').click();
        expect((await yak.waitForSent('POST', create)).body).toEqual({ file: 'BUILDMD0000000000000000000', version: 1 });
        await expect(page.getByTestId('idea-ticket-running')).toBeVisible();
        await expect(page.getByTestId('idea-create-ticket')).toBeDisabled();
    });

    test('says when no ticket came back, and shows the ticket when one did', async ({ yak, page }) => {
        await open(yak, (props) => {
            canCreate(props);
            props.idea!.tickets = { 'build.md': 'missing' };
        });
        await page.getByTestId('idea-ticket').click();
        await expect(page.getByTestId('idea-ticket-missing')).toContainText('No ticket came back from Linear. The text is kept.');
        await expect(page.getByTestId('idea-create-ticket')).toHaveText('Try again');

        await page.goto('about:blank');
        await open(yak, (props) => {
            canCreate(props);
            props.idea!.tickets = { 'build.md': 'linked' };
            props.familyLinearIssues.issues = [{ rowId: 1, identifier: 'ENG-101', title: 'Dark invoices', url: 'https://linear.app/acme/issue/ENG-101', stateName: 'Todo', stateType: 'unstarted', assigneeName: null, isPrimary: true }] as never;
        });
        await page.getByTestId('idea-ticket').click();
        await expect(page.getByTestId('idea-tickets').getByRole('link')).toHaveAttribute('href', 'https://linear.app/acme/issue/ENG-101');
        await expect(page.getByTestId('idea-create-ticket')).toHaveCount(0);
    });

    test('without Linear the text can be copied, with the reason', async ({ yak, page }) => {
        await open(yak);
        await page.getByTestId('idea-ticket').click();
        await expect(page.getByTestId('idea-ticket-blocked')).toContainText('Linear is not connected to Yak.');
        await expect(page.getByTestId('idea-copy-text')).toBeVisible();
        await expect(page.getByTestId('idea-create-ticket')).toHaveCount(0);
    });

    test('asks for the text when there is none, from both buttons', async ({ yak, page }) => {
        await open(yak, without('build.md'));
        await page.getByTestId('idea-build').click();
        await expect(page.getByTestId('idea-request-dialog')).toContainText('Build it');
        await expect(page.getByTestId('idea-text-missing')).toBeVisible();
        await page.keyboard.press('Escape');

        yak.answer('POST', '/threads/dream011/messages', ({ body }) => {
            yak.props.messages.push({ ...yak.props.messages[0], id: 'write', text: 'Write the full request of this idea as the shared file build.md. When it needs more than one build, write one build-<name>.md for each.', sendKey: body?.send_key ?? null, sentAt: '2026-03-02T09:31:00+00:00' });
            yak.props.composer.state = 'working';

            return { json: { status: 'sent' } };
        });
        await page.getByTestId('idea-ticket').click();
        await page.getByTestId('idea-write-text').click();
        await expect(page.getByTestId('idea-text-writing')).toBeVisible();
        expect(JSON.stringify((await yak.waitForSent('POST', '/threads/dream011/messages')).body)).toContain('build.md');
        await expect(page.getByTestId('idea-create-ticket')).toHaveCount(0);
    });

    test('Build it fills the start form: private, with the repository of the text, and leaves the kept draft alone', async ({ yak, page }) => {
        const { props } = savedPage('new-thread/ready');
        await open(yak, (idea) => {
            Object.assign(idea, { newThread: { ...props, defaultVisibility: 'team' } });
        });
        const draft = () => page.evaluate(() => JSON.stringify(Object.entries(localStorage).filter(([key]) => key.toLowerCase().includes('draft'))));
        const before = await draft();
        await page.getByTestId('idea-build').click();

        await expect(page.getByTestId('start-thread-description')).toHaveValue(request);
        await expect(page.getByTestId('start-mode-fix')).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByTestId('start-visibility-private')).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByRole('dialog').getByText('acme/app').first()).toBeVisible();
        expect(yak.sentTo('POST', '/threads')).toHaveLength(0);
        expect(await draft()).toBe(before);

        await page.getByRole('button', { name: 'Start change' }).click();
        expect((await yak.waitForSent('POST', '/threads')).body).toMatchObject({ mode: 'fix', repo: 'acme/app', visibility: 'private', description: request, idea: 'dream011', idea_request: 'build.md', idea_request_version: 1 });
    });

    test('the files that the text names come along, and the form names the ones that cannot', async ({ yak, page }) => {
        const { props } = savedPage('new-thread/ready');
        await open(yak, (idea) => {
            Object.assign(idea, { newThread: props });
            idea.sharedFiles.find((file: { name: string }) => file.name === 'first-sketch.html')!.sizeBytes = 999_000_000;
        }, 'Needs acme/app. Follow dark-invoices.html and first-sketch.html.');
        await page.getByTestId('idea-build').click();

        await expect(page.getByTestId('start-files-left')).toContainText('first-sketch.html (over');
        await expect(page.getByTestId('start-files-left')).not.toContainText('dark-invoices.html');
        await expect(page.getByTestId('start-thread-description')).toHaveValue('Needs acme/app. Follow dark-invoices.html and first-sketch.html. [File #1] ');
        await page.getByRole('button', { name: 'Start change' }).click();
        const sent = await yak.waitForSent('POST', '/threads');
        expect(String(sent.body)).toContain('filename="dark-invoices.html"');
        expect(String(sent.body)).not.toContain('filename="first-sketch.html"');
    });

    test('the text of a private idea is never kept as a draft, also when New thread is asked for again', async ({ yak, page }) => {
        const { props } = savedPage('new-thread/ready');
        await open(yak, (idea) => void Object.assign(idea, { newThread: props }));
        await page.getByTestId('idea-build').click();
        await expect(page.getByTestId('start-thread-description')).toHaveValue(request);

        await page.evaluate(() => window.dispatchEvent(new CustomEvent('yak:open-new-thread')));
        await page.getByTestId('start-thread-description').fill(`${request} More.`);
        await expect(page.getByTestId('start-thread-description')).toHaveValue(`${request} More.`);
        expect(await page.evaluate(() => window.localStorage.getItem('yak.newThreadDraft'))).toBeNull();
    });

    test('an idea with two builds lists them, and each has its own form and ticket', async ({ yak, page }) => {
        const { props } = savedPage('new-thread/ready');
        await open(yak, (idea) => {
            canCreate(idea);
            twoRequests(idea);
            idea.idea!.tickets = { 'build-api.md': 'linked' };
            Object.assign(idea, { newThread: props });
        });

        await page.getByTestId('idea-ticket').click();
        await expect(page.getByTestId('idea-requests').getByRole('button')).toHaveText(['The request: api, has a ticket', 'The request: site']);
        await expect(page.getByTestId('idea-text')).toHaveText('The API');
        await expect(page.getByTestId('idea-create-ticket')).toHaveCount(0);
        await page.getByRole('button', { name: 'The request: site' }).click();
        await expect(page.getByTestId('idea-text')).toHaveText('The site');
        await page.getByTestId('idea-create-ticket').click();
        expect((await yak.waitForSent('POST', create)).body).toEqual({ file: 'BUILDSITE', version: 1 });
        await page.keyboard.press('Escape');

        await page.getByTestId('idea-build').click();
        await page.getByTestId('idea-requests').getByRole('button', { name: 'The request: site' }).click();
        await page.getByTestId('idea-open-form').click();
        await expect(page.getByTestId('start-thread-description')).toHaveValue('The site');
    });

    test('links the builds that started, and offers only the text that has none', async ({ yak, page }) => {
        await open(yak, (idea) => {
            twoRequests(idea);
            idea.idea!.builds = [build({ request: 'build-api.md' }), build({ key: '8', id: null, title: null, text: 'Done', tone: 'ok' })];
        });

        await page.getByTestId('idea-builds-button').click();
        await expect(page.getByTestId('idea-builds-button')).toHaveText('2 builds');
        await expect(page.getByTestId('idea-build-7').getByRole('link')).toHaveAttribute('href', '/threads/build007');
        await expect(page.getByTestId('idea-build-7')).toContainText('Dark invoices APIWorking');
        await expect(page.getByTestId('idea-build-8')).toContainText('A build of this idea');
        await expect(page.getByTestId('idea-build-8').getByRole('link')).toHaveCount(0);
        await expect(page.getByTestId('idea-build-again')).toHaveCount(0);
        await page.keyboard.press('Escape');

        await page.getByTestId('idea-build').click();
        const dialog = page.getByTestId('idea-request-dialog');
        await expect(dialog.getByTestId('idea-text')).toHaveText('The site');
        await expect(dialog.getByTestId('idea-requests')).toHaveCount(0);
        await expect(dialog.getByTestId('idea-build-7').getByRole('link')).toBeVisible();
    });

    test('with a build for every text, only Build again is left, which offers them all', async ({ yak, page }) => {
        await open(yak, (idea) => {
            twoRequests(idea);
            idea.idea!.builds = [build({ request: 'build-api.md' }), build({ key: '8', request: 'build-site.md' })];
        });
        await expect(page.getByTestId('idea-builds-button')).toBeVisible();
        await expect(page.getByTestId('idea-build')).toHaveCount(0);

        await page.getByTestId('idea-builds-button').click();
        await page.getByTestId('idea-build-again').click();
        await expect(page.getByTestId('idea-request-dialog')).toContainText('Build again');
        await expect(page.getByTestId('idea-requests').getByRole('button')).toHaveText(['The request: api, has a build', 'The request: site, has a build']);
    });

    test('a text over the limit of the form is kept whole, and the form says so', async ({ yak, page }) => {
        const { props } = savedPage('new-thread/ready');
        const long = `Needs acme/app.\n${'a'.repeat(10_000)}`;
        await open(yak, (idea) => {
            Object.assign(idea, { newThread: props });
        }, long);
        await page.getByTestId('idea-build').click();

        await expect(page.getByTestId('start-too-long')).toContainText('10,000');
        await expect(page.getByTestId('start-thread-description')).toHaveValue(long);
        await expect(page.getByRole('button', { name: 'Start change' })).toBeDisabled();
    });

    test('somebody who only reads sees everything and no action', async ({ yak, page }) => {
        await open(yak, (props) => {
            props.canDrive = false;
            props.composer.state = 'readonly';
            props.familyLinearIssues.canEdit = false;
        });
        await expect(page.getByTestId('shared-file-view')).toBeVisible();
        await row(page, 'where-are-we.html').getByRole('button').click();
        await expect(page.getByTestId('where-open')).toBeVisible();
        reply(yak, '<p>Here is version 2.</p>\n<p>Next:</p>\n<ul>\n<li>Show it on a phone</li>\n</ul>\n');
        await expect(page.getByText('Here is version 2.')).toBeVisible();
        for (const part of ['idea-rest', 'idea-ticket', 'idea-build', 'idea-suggestions']) {
            await expect(page.getByTestId(part)).toHaveCount(0);
        }
        await expect(page.getByRole('button', { name: /^Answer/ })).toHaveCount(0);
    });

    test('says that the first picture is being made, for how long and with what', async ({ yak, page }) => {
        await open(yak, (props) => {
            props.composer.state = 'working';
            props.steps = [{ title: 'Drawing the list', state: 'active' }] as never;
        }, request, 'ideas/thread');
        await expect(page.getByTestId('idea-first-picture')).toBeVisible();
        await expect(page.getByTestId('idea-first-picture-now')).toHaveText('Now: Drawing the list');
        await expect(page.getByTestId('everything-so-far')).toHaveCount(0);
    });

    test('work on the next version stands in the row, and the picture stays', async ({ yak, page }) => {
        await open(yak, (props) => {
            props.composer.state = 'working';
        });
        await expect(page.getByTestId('idea-work-running')).toBeVisible();
        await expect(page.getByTestId('shared-file-view')).toHaveAttribute('data-file-id', invoices);
    });

    test('a helper that failed shows until a later turn, also one that starts no helper', async ({ yak, page }) => {
        const { props: other } = savedPage('thread/conversation/agents');
        const run = (runId: string, isLatestRun: boolean) => ({ ...other.runs[0], runId, isLatestRun, isActive: false });
        const failed = { ...other.agents.agents[0], status: 'failed', startedByTurnId: 7, description: 'Draw the print view' };
        await open(yak, (props) => Object.assign(props, { agents: { ...props.agents, agents: [failed] }, runs: [run('7', true)] }));
        await expect(page.getByTestId('idea-work-failed')).toContainText('This did not work');

        yak.props.runs = [run('7', false), run('8', true)] as never;
        await page.reload();
        await expect(page.getByTestId('idea-row-item').first()).toBeVisible();
        await expect(page.getByTestId('idea-work-failed')).toHaveCount(0);

        // Yak answers a helper that ended after its turn in a run of its own.
        yak.props.agents.agents = [{ ...failed, followUpTurnId: 8 }] as never;
        await page.reload();
        await expect(page.getByTestId('idea-work-failed')).toContainText('This did not work');
    });

    test('a failed turn and a lost file leave the rest usable', async ({ yak, page }) => {
        await open(yak, (props) => {
            props.stopped = { summary: 'Claude did not answer.', isFailure: true } as never;
            props.actions.canRetry = true;
            props.sharedFiles.find((file: { id: string }) => file.id === invoices)!.page!.isGone = true;
        });
        await expect(page.getByTestId('page-gone')).toBeVisible();
        await page.getByTestId('idea-work-stopped').getByTestId('idea-try-again').click();
        await yak.waitForSent('POST', '/threads/dream011/retry');
        await row(page, 'first-sketch.html').getByRole('button').click();
        await expect(page.getByTestId('output-frame')).toBeVisible();
    });
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('the three ways on are in the menu', async ({ yak, page }) => {
        await open(yak, canCreate);
        await expect(page.getByTestId('idea-ticket')).toHaveCount(0);
        await page.getByTestId('thread-menu').click();
        await expect(page.getByTestId('thread-menu-idea-build')).toBeVisible();
        await expect(page.getByTestId('thread-menu-rest')).toBeVisible();
        await page.getByTestId('thread-menu-idea-ticket').click();
        await expect(page.getByTestId('idea-text')).toHaveText(request);
    });

    test('the builds are in the menu, and one opens its thread', async ({ yak, page }) => {
        await open(yak, (idea) => {
            idea.idea!.builds = [build()];
        });
        await page.getByTestId('thread-menu').click();
        await expect(page.getByTestId('thread-menu-idea-build')).toHaveText('Build again');
        await expect(page.getByTestId('thread-menu-idea-build-7')).toContainText('Working');
        await page.getByTestId('thread-menu-idea-build-7').click();
        await yak.waitForSent('GET', '/threads/build007');
    });
});
