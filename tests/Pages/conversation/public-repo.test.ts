import { expect, test } from '../support/yak.ts';
import { openPalette } from '../shell/helpers.ts';
import { phone } from '../phone/helpers.ts';

test.use({ viewport: { width: 1440, height: 900 } });

test.describe('a thread in a public repo', () => {
    test('shows the badge, the strip above the message box, the limits and the card', async ({ yak, page }) => {
        await yak.open('thread/public/limited');

        await expect(page.getByTestId('thread-header-meta').getByTestId('public-repo-badge')).toHaveText('Public repo');
        await expect(page.getByTestId('thread-composer').getByTestId('public-repo-strip')).toHaveText('Public repo. Yak can only use acme/cli here.');
        const overview = page.getByTestId('overview-public-repo');
        await expect(overview).toContainText('Read code, push branches, open pull requests');
        await expect(overview).toContainText('Docs and public packages');
        await expect(overview).toContainText('Yak cannot read them here');
        await expect(overview.getByTestId('public-limits-connections')).toHaveText('Active now: Acme Errors, Acme Tracker');
        await expect(overview.getByTestId('public-limits-why')).toContainText('Anyone can write issues and comments on a public repo, and Yak reads them.');
        await expect(page.getByTestId('public-limit-title')).toHaveText('Tracker is off in public repo threads');
        await expect(page.getByTestId('public-limit-body')).toHaveText('Yak wanted to read ENG-123. Paste the part it needs, and leave out anything private, because it can end up in the pull request.');
    });

    test('keeps the strip after a message is sent', async ({ yak, page }) => {
        await yak.open('thread/public/limited');
        yak.answer('POST', '/threads/thread01/messages', {});

        await page.getByTestId('thread-composer-input').fill('ENG-123 asks for a flag');
        await page.getByTestId('thread-send').click();
        await yak.waitForSent('POST', '/threads/thread01/messages');

        await expect(page.getByTestId('public-repo-strip')).toBeVisible();
    });

    test('Add details puts the cursor in the message box and keeps what was typed', async ({ yak, page }) => {
        await yak.open('thread/public/limited');
        await page.getByTestId('thread-composer-input').fill('Draft: ');
        await page.getByTestId('thread-header-meta').click();

        await page.getByTestId('public-limit-add-details').click();

        await expect(page.getByTestId('thread-composer-input')).toBeFocused();
        await page.keyboard.type('ENG-123');
        await expect(page.getByTestId('thread-composer-input')).toHaveValue('Draft: ENG-123');
    });

    test('shows no button to a person who may not write in the thread', async ({ yak, page }) => {
        await yak.open('thread/public/limited', (props) => {
            props.composer.state = 'readonly';
        });

        await expect(page.getByTestId('public-limit-card')).toBeVisible();
        await expect(page.getByTestId('public-limit-add-details')).toHaveCount(0);
    });

    test('a card that arrives while the page is open shows', async ({ yak, page }) => {
        await yak.open('thread/public/limited');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);

        yak.append('public_limit', { source: 'Error tracker', needed: 'issue 42' });

        await expect(page.getByTestId('public-limit-title').filter({ hasText: 'Error tracker is off in public repo threads' })).toHaveCount(1);
        await expect(page.getByTestId('public-limit-card')).toHaveCount(2);
    });

    test('shows what Yak asked for as plain text, cut when long, with a way to read it all', async ({ yak, page }) => {
        const needed = `<b>the log</b> [link](https://example.test) ${'x'.repeat(400)}END`;
        await yak.open('thread/public/limited');
        yak.answers['/threads/thread01/events'].events.find((event: { type: string }) => event.type === 'public_limit').data = { source: 'Tracker', needed };
        await page.reload();
        const body = page.getByTestId('public-limit-body');

        await expect(body).toContainText('<b>the log</b> [link](https://example.test)');
        await expect(body.locator('b, a')).toHaveCount(0);
        expect(await body.evaluate((element) => element.scrollHeight > element.clientHeight)).toBe(true);

        await page.getByTestId('public-limit-toggle').click();

        await expect(body).toContainText('END');
        expect(await body.evaluate((element) => element.scrollHeight <= element.clientHeight + 1)).toBe(true);
    });

    test('a card stays readable after the person answered, without its button', async ({ yak, page }) => {
        await yak.open('thread/public/limited');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);

        yak.append('entry', { role: 'user', text: 'ENG-123 asks for a flag', kind: 'steer' });

        await expect(page.getByTestId('public-limit-card')).toHaveAttribute('data-answered', 'true');
        await expect(page.getByTestId('public-limit-add-details')).toHaveCount(0);
        await expect(page.getByTestId('public-limit-body')).toBeVisible();
    });

    test('keeps the card after a reload', async ({ yak, page }) => {
        await yak.open('thread/public/limited');
        await page.reload();

        await expect(page.getByTestId('public-limit-card')).toHaveCount(1);
    });

    test('names the button Open public pull request in the header, its menu and the keyboard menu', async ({ yak, page }) => {
        await yak.open('thread/public/limited');
        const button = page.getByTestId('thread-header-open-pr').getByTestId('open-pull-request');

        await expect(button).toHaveText('Open public pull request');
        await page.getByTestId('open-pull-request-menu').click();
        await expect(page.getByTestId('open-pull-request-menu-open')).toHaveText('Open public pull request');
        await page.keyboard.press('Escape');

        await openPalette(page);
        await page.getByTestId('app-palette').fill('public pull');
        await expect(page.getByTestId('palette-action-thread-create-pull-request')).toContainText('Open public pull request');
    });

    test('the confirmation of a private thread says that the pull request is public', async ({ yak, page }) => {
        await yak.open('thread/cards/private-owner', (props) => {
            props.publicRepoLimits = { repo: 'acme/cli', activeConnections: [], hasHiddenConnections: false };
        });

        await page.getByTestId('thread-header-open-pr').getByTestId('open-pull-request').click();

        await expect(page.getByTestId('private-publish-dialog')).toContainText('the pull request is public');
        await expect(page.getByTestId('private-publish-confirm')).toHaveText('Open public pull request anyway');
        await page.getByTestId('private-publish-confirm').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/pull-request')).body).toMatchObject({ acknowledged_private_publish: true });
    });

    test('says Opening public pull request while it opens', async ({ yak, page }) => {
        await yak.open('thread/public/limited');
        yak.answer('POST', '/threads/thread01/pull-request', () => {
            yak.props.thread.pullRequestOpening = { state: 'opening', error: null, at: '2026-03-02T09:30:01+00:00' };
        });

        await page.getByTestId('open-pull-request').click();

        await expect(page.getByTestId('open-pull-request')).toHaveText('Opening public pull request…');
    });

    test('the hint of the changes view says public pull request', async ({ yak, page }) => {
        await yak.open('thread/public/limited');
        await page.getByTestId('thread-header-diff').click();

        await expect(page.getByTestId('changes-review-bar')).toContainText('Open a public pull request');
        await expect(page.getByTestId('changes-review-bar').getByTestId('open-pull-request')).toHaveText('Open public pull request');
    });

    test('offers no Add details where the message box cannot take text', async ({ yak, page }) => {
        for (const state of ['disabled_closed', 'disabled_blocked', 'disabled_computer', 'legacy'] as const) {
            await yak.open('thread/public/limited', (props) => {
                props.composer.state = state;
            });

            await expect(page.getByTestId('public-limit-card')).toBeVisible();
            await expect(page.getByTestId('public-limit-add-details')).toHaveCount(0);
        }
    });

    test('announces a card that arrives live, and not one of the history', async ({ yak, page }) => {
        await yak.open('thread/public/limited');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
        await expect(page.getByTestId('public-limit-card')).toHaveCount(1);
        await expect(page.getByTestId('public-limit-card').first()).not.toHaveAttribute('role', 'status');

        yak.append('public_limit', { source: 'Error tracker', needed: 'issue 42' });

        await expect(page.getByTestId('public-limit-card')).toHaveCount(2);
        await expect(page.getByTestId('public-limit-card').nth(1)).toHaveAttribute('role', 'status');
        await expect(page.getByTestId('public-limit-card').first()).not.toHaveAttribute('role', 'status');
    });

    test('a request that comes again after the person answered waits again, with its own button', async ({ yak, page }) => {
        await yak.open('thread/public/limited');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);

        yak.append('entry', { role: 'user', text: 'ENG-123 asks for a flag', kind: 'steer' });
        await expect(page.getByTestId('public-limit-card')).toHaveAttribute('data-answered', 'true');
        yak.append('public_limit', { source: 'Tracker', needed: 'ENG-123' });

        await expect(page.getByTestId('public-limit-card')).toHaveCount(2);
        await expect(page.getByTestId('public-limit-card').nth(1)).toHaveAttribute('data-answered', 'false');
        await expect(page.getByTestId('public-limit-add-details')).toHaveCount(1);
    });

    test('keeps a long repo name inside the header', async ({ yak, page }) => {
        const repo = `acme/${'a-very-long-repository-name-'.repeat(4)}end`;
        await yak.open('thread/public/limited', (props) => {
            props.publicRepoLimits!.repo = repo;
            props.thread.repo = repo;
        });

        const meta = page.getByTestId('thread-header-meta');
        await expect(meta.getByTestId('public-repo-badge')).toBeVisible();
        expect(await meta.evaluate((element) => element.scrollWidth <= element.clientWidth + 1)).toBe(true);
        await expect(page.getByTestId('public-repo-strip')).toContainText('end here.');
    });

    test('fits a phone: badge, strip, card and the limits', async ({ yak, page }) => {
        await page.setViewportSize(phone.viewport);
        await yak.open('thread/public/limited');

        await expect(page.getByTestId('thread-header-phone-meta').getByTestId('public-repo-badge')).toBeVisible();
        await expect(page.getByTestId('public-repo-strip')).toBeVisible();
        await expect(page.getByTestId('public-limit-add-details')).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    });
});

test.describe('a thread that is not in a public repo, or has no limits', () => {
    test('shows no badge, strip, list or card', async ({ yak, page }) => {
        await yak.open('thread/cards/ready-for-pull-request');

        await expect(page.getByTestId('thread-composer')).toBeVisible();
        for (const id of ['public-repo-badge', 'public-repo-strip', 'overview-public-repo', 'public-limit-card']) {
            await expect(page.getByTestId(id)).toHaveCount(0);
        }
        await expect(page.getByTestId('open-pull-request')).toHaveText('Open PR');
    });

    test('a thread that Yak stopped because its repo became public shows its sentence and no message box or strip', async ({ yak, page }) => {
        await yak.open('thread/public/stopped');

        await expect(page.getByTestId('thread-notice')).toContainText('acme/app is public on GitHub now. This thread had private access, so Yak stopped it. Start a new thread to go on.');
        await expect(page.getByTestId('thread-composer')).toHaveCount(0);
        await expect(page.getByTestId('public-repo-strip')).toHaveCount(0);
    });
});

test.describe('a sub-thread beside the board', () => {
    test('shows the strip in the side frame', async ({ yak, page }) => {
        await yak.open('thread/phone/frame', (props) => {
            props.publicRepoLimits = { repo: 'acme/cli', activeConnections: [], hasHiddenConnections: false };
        });

        await expect(page.getByTestId('panel-frame-header')).toBeVisible();
        await expect(page.getByTestId('panel-frame-header').getByTestId('public-repo-badge')).toBeVisible();
        await expect(page.getByTestId('public-repo-strip')).toHaveText('Public repo. Yak can only use acme/cli here.');
    });
});
