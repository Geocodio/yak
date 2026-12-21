import { expect, test } from '../support/yak.ts';
import { openPalette } from '../shell/helpers.ts';
import { phone } from '../phone/helpers.ts';

test.use({ viewport: { width: 1440, height: 900 } });

test.describe('a thread in a public repo', () => {
    test('shows the badge with the limits on hover, the card, and no strip above the message box', async ({ yak, page }) => {
        await yak.open('thread/public/limited');

        const badge = page.getByTestId('thread-header-meta').getByTestId('public-repo-badge');
        await expect(badge).toHaveText('Public repo');
        await expect(page.getByTestId('public-repo-strip')).toHaveCount(0);
        await expect(page.getByTestId('overview-public-repo')).toHaveCount(0);
        await badge.hover();
        const overview = page.getByTestId('public-repo-tooltip');
        await expect(overview).toContainText('Read code, push branches, open pull requests');
        await expect(overview).toContainText('Docs and public packages');
        await expect(overview).toContainText('Yak cannot read them here');
        await expect(overview.getByTestId('public-limits-connections')).toHaveText('Off this turn: Turn started by Yak');
        await expect(overview.getByTestId('public-limits-why')).toContainText('Anyone can write issues and comments on a public repo, and Yak reads them.');
        await expect(page.getByTestId('public-limit-title')).toHaveText('Tracker is off in public repo threads');
        await expect(page.getByTestId('public-limit-body')).toHaveText('Yak wanted to read ENG-123. Paste the part it needs, and leave out anything private, because it can end up in the pull request.');
    });

    test('while connections are on, nothing sits above the message box and the limits list the connections in use', async ({ yak, page }) => {
        await yak.open('thread/public/limited', (props) => {
            props.publicRepoLimits!.connectionsOff = null;
        });

        await expect(page.getByTestId('thread-composer')).toBeVisible();
        await expect(page.getByTestId('connections-line')).toHaveCount(0);
        await page.getByTestId('thread-header-meta').getByTestId('public-repo-badge').hover();
        const overview = page.getByTestId('public-repo-tooltip');
        await expect(overview.getByTestId('public-limits-connections')).toHaveText('Acme Errors, Acme Tracker');
        await expect(overview).not.toContainText('Off this turn');
    });

    test('says that connections are active when the viewer may see none of them', async ({ yak, page }) => {
        await yak.open('thread/public/limited', (props) => {
            props.publicRepoLimits = { ...props.publicRepoLimits!, activeConnections: [], hasHiddenConnections: true, connectionsOff: null };
        });

        await page.getByTestId('thread-header-meta').getByTestId('public-repo-badge').hover();
        await expect(page.getByTestId('public-repo-tooltip').getByTestId('public-limits-connections')).toHaveText('Active now');
    });

    test('while only Sentry is on, one line above the message box says why, and the limits say it too', async ({ yak, page }) => {
        await yak.open('thread/public/connections-off');

        const line = page.getByTestId('thread-composer').getByTestId('connections-line');
        await expect(line).toHaveText(/^Only Sentry is on\s*Started by a Sentry alert$/);
        await expect(line.getByTestId('connections-reason')).toHaveAttribute('title', 'Started by a Sentry alert');
        await page.getByTestId('thread-header-meta').getByTestId('public-repo-badge').hover();
        await expect(page.getByTestId('public-repo-tooltip').getByTestId('public-limits-connections')).toHaveText('Off this turn, except Sentry: Started by a Sentry alert');
    });

    test('a person turns all connections on after a warning, and off again with one press', async ({ yak, page }) => {
        await yak.open('thread/public/connections-off', (props) => {
            props.publicRepoLimits!.connectionsSwitch!.canPress = true;
        });
        const line = page.getByTestId('connections-line');
        yak.answer('POST', '/threads/thread01/connections', () => {
            yak.props.publicRepoLimits = { ...yak.props.publicRepoLimits, connectionsOff: null, connectionsSwitch: { turnedOnBy: 'Jane', isFromNextTurn: false, canPress: true } };
        });
        yak.answer('DELETE', '/threads/thread01/connections', () => {
            yak.props.publicRepoLimits.connectionsOff = { text: 'Started by Slack', isSentryOn: false };
            yak.props.publicRepoLimits.connectionsSwitch.turnedOnBy = null;
        });

        await line.getByRole('button', { name: 'Turn on all' }).click();
        await expect(page.getByRole('alertdialog')).toContainText('Yak can use Sentry when a person with write access sends a message.');
        expect(yak.sentTo('POST', '/threads/thread01/connections')).toHaveLength(0);
        await page.getByTestId('connections-turn-on').click();

        await expect(line).toHaveText(/^Connections on\s*Turned on by Jane\s*Turn off$/);
        await line.getByRole('button', { name: 'Turn off' }).click();
        await expect(line).toHaveText(/^Connections off\s*Started by Slack\s*Turn on$/);
    });

    test('the warning also names connections that only other people may use', async ({ yak, page }) => {
        await yak.open('thread/public/connections-off', (props) => {
            props.publicRepoLimits!.connectionsSwitch!.canPress = true;
            props.publicRepoLimits!.hasHiddenConnections = true;
        });

        await page.getByTestId('connections-switch').click();

        await expect(page.getByRole('alertdialog')).toContainText('Yak can use Sentry and connections that only other people may use when a person');
    });

    test('says that connections wait for the next turn after they were turned on', async ({ yak, page }) => {
        await yak.open('thread/public/connections-off', (props) => {
            props.publicRepoLimits!.connectionsSwitch = { turnedOnBy: 'Jane', isFromNextTurn: true, canPress: false };
        });

        await expect(page.getByTestId('connections-line')).toHaveText(/^Connections on from the next turn\s*Turned on by Jane$/);
        await expect(page.getByTestId('connections-switch')).toHaveCount(0);

        // A person's turn that runs already keeps the tools it started with.
        await yak.open('thread/public/connections-off', (props) => {
            props.publicRepoLimits!.connectionsOff = null;
            props.publicRepoLimits!.connectionsSwitch = { turnedOnBy: 'Jane', isFromNextTurn: true, canPress: false };
        });
        await expect(page.getByTestId('connections-line')).toHaveText(/^Connections on from the next turn\s*Turned on by Jane$/);
    });

    test('says that connections are off, and why, when they were turned on but a person has no write access', async ({ yak, page }) => {
        await yak.open('thread/public/connections-off', (props) => {
            props.publicRepoLimits!.connectionsOff = { text: 'Sam joined without write access', isSentryOn: false };
            props.publicRepoLimits!.connectionsSwitch = { turnedOnBy: 'Jane', isFromNextTurn: false, canPress: true };
        });

        await expect(page.getByTestId('connections-line')).toHaveText(/^Connections off this turn\s*Sam joined without write access\s*Turn off$/);
    });

    test('only the top row above the message box has round corners', async ({ yak, page }) => {
        const radius = (testId: string) => page.getByTestId(testId).evaluate((element) => getComputedStyle(element).borderTopLeftRadius);
        await yak.open('thread/public/connections-off');

        await expect(page.getByTestId('thread-working-bar')).toBeVisible();
        expect(await radius('connections-line')).not.toBe('0px');
        expect(await radius('thread-working-bar')).toBe('0px');

        await yak.open('thread/public/connections-off', (props) => {
            props.publicRepoLimits!.connectionsOff = null;
        });
        await expect(page.getByTestId('thread-working-bar')).toBeVisible();
        await expect(page.getByTestId('connections-line')).toHaveCount(0);
        expect(await radius('thread-working-bar')).not.toBe('0px');
    });

    test('Add details puts the cursor in the message box and keeps what was typed', async ({ yak, page }) => {
        await yak.open('thread/public/limited');
        await page.getByTestId('thread-composer-input').fill('Draft: ');
        await page.getByTestId('thread-composer-input').blur();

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

    test('only the newest card has the button, and a prompt after it does not take it away', async ({ yak, page }) => {
        await yak.open('thread/public/limited');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);

        yak.append('public_limit', { source: 'Error tracker', needed: 'issue 42' });
        await expect(page.getByTestId('public-limit-card')).toHaveCount(2);
        yak.append('entry', { role: 'user', text: 'The CI run failed on the branch', kind: 'prompt' });

        await expect(page.getByTestId('public-limit-add-details')).toHaveCount(1);
        await expect(page.getByTestId('public-limit-card').nth(1).getByTestId('public-limit-add-details')).toBeVisible();
        await expect(page.getByTestId('public-limit-card').first().getByTestId('public-limit-body')).toContainText('ENG-123');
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

    test('keeps a long repo name inside the header', async ({ yak, page }) => {
        const repo = `acme/${'a-very-long-repository-name-'.repeat(4)}end`;
        await yak.open('thread/public/limited', (props) => {
            props.publicRepoLimits!.repo = repo;
            props.thread.repo = repo;
        });

        const meta = page.getByTestId('thread-header-meta');
        await expect(meta.getByTestId('public-repo-badge')).toBeVisible();
        expect(await meta.evaluate((element) => element.scrollWidth <= element.clientWidth + 1)).toBe(true);
    });

    test('fits a phone: badge, card and the limits', async ({ yak, page }) => {
        await page.setViewportSize(phone.viewport);
        await yak.open('thread/public/limited');

        await expect(page.getByTestId('thread-header-phone-meta').getByTestId('public-repo-badge')).toBeVisible();
        await expect(page.getByTestId('public-limit-add-details')).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    });
});

test.describe('a thread in a public repo on a phone', () => {
    test.use(phone);

    test('a long reason for connections being off ends in an ellipsis and keeps its whole text', async ({ yak, page }) => {
        const reason = "Sam's Linear is shared and not scoped to this repo";
        await yak.open('thread/public/connections-off', (props) => {
            props.publicRepoLimits!.connectionsOff = { text: reason, isSentryOn: false };
            props.publicRepoLimits!.connectionsSwitch = null;
        });

        const text = page.getByTestId('connections-reason');
        await expect(text).toHaveAttribute('title', reason);
        expect(await text.evaluate((element) => element.scrollWidth > element.clientWidth)).toBe(true);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    });

    test('a tap on the badge opens the limits', async ({ yak, page }) => {
        await yak.open('thread/public/limited');

        await page.getByTestId('thread-header-phone-meta').getByTestId('public-repo-trigger').tap();

        await expect(page.getByTestId('public-repo-tooltip')).toContainText('Off for public repos');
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
    test('shows the badge in the side frame', async ({ yak, page }) => {
        await yak.open('thread/phone/frame', (props) => {
            props.publicRepoLimits = { repo: 'acme/cli', activeConnections: [], hasHiddenConnections: false };
        });

        await expect(page.getByTestId('panel-frame-header')).toBeVisible();
        await expect(page.getByTestId('panel-frame-header').getByTestId('public-repo-badge')).toBeVisible();
    });
});
