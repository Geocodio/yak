import { expect, savedPage, test } from '../support/yak.ts';

test.describe('teleport', () => {
    test('shows the dialog with the command for a thread that Yak owns', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-from-yak');

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-teleport').click();

        const dialog = page.getByTestId('teleport-dialog');
        await expect(dialog).toContainText('Only committed work travels');
        await expect(dialog).toContainText('Or open it in one click');
        await expect(dialog).toContainText('yak://teleport/thread01');
        await expect(page.getByTestId('teleport-command')).toContainText('yak teleport thread01');
        await expect(dialog).toContainText('$ yak teleport thread01');
        await expect(page.getByTestId('teleport-link')).toHaveAttribute('href', 'yak://teleport/thread01');
    });

    test('shows the setup instead of the command when the person has no computer', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-from-yak', ({ teleport, setup }) => {
            teleport.hasDevices = false;
            setup!.hasDevice = false;
        });

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-teleport').click();

        await expect(page.getByTestId('teleport-dialog')).toBeVisible();
        await expect(page.getByTestId('teleport-install-command')).toBeVisible();
        await expect(page.getByTestId('teleport-command')).toHaveCount(0);
    });

    test('Done on a private thread sends the request at once, like on a team thread', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-from-yak', (props) => {
            props.publishWarning = true;
        });

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-teleport').click();
        await page.getByTestId('teleport-done').click();

        expect((await yak.waitForSent('POST', '/threads/thread01/teleport-request')).body).toMatchObject({ acknowledged_private_publish: true });
    });

    test('shows the card in place of the message box with the held events, and the dialog to teleport back', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-on-computer');

        await expect(page.getByTestId('teleport-card')).toContainText('This thread is on Work Mac');
        await expect(page.getByTestId('on-computer-badge')).toHaveText('On Work Mac');
        await expect(page.getByTestId('teleport-up-card')).toBeVisible();
        await expect(page.getByTestId('thread-composer')).toHaveCount(0);
        await expect(page.getByTestId('teleport-notice')).toHaveCount(0);
        await expect(page.getByTestId('thread-group-teleported')).toContainText('On Work Mac');
        await expect(page.getByTestId('held-event-card')).toContainText('CI failed on the pull request');

        await page.getByTestId('thread-menu').click();
        await expect(page.getByTestId('thread-menu-teleport')).toHaveText('Teleport to Yak');
        await page.getByTestId('thread-menu-teleport').click();

        await expect(page.getByTestId('teleport-dialog')).toBeVisible();
        await expect(page.getByTestId('teleport-command')).toContainText('/yak:yak teleport');
        await expect(page.getByTestId('teleport-command-with-message')).toBeVisible();
        await expect(page.getByTestId('teleport-dialog')).toContainText('read-only');
    });

    test('keeps the messages that wait for Yak in view, and lets the person remove one', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-on-computer', (props) => {
            props.queuedMessages = savedPage('thread/queue/waiting').props.queuedMessages;
        });

        await expect(page.getByTestId('thread-queued-messages')).toContainText('waits until the thread is back');
        await expect(page.getByTestId('thread-queued-messages')).toContainText('add docs afterwards');
        await page.getByTestId('queued-message-remove-1').click();
        await yak.waitForSent('DELETE', '/threads/thread01/queued-messages/1');
    });

    test('shows a teammate who has the thread, without a teleport button', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-teammate');

        await expect(page.getByTestId('teleport-card')).toContainText('Priya Shah has this thread on their computer');
        await expect(page.getByTestId('teleport-card')).toContainText('Only Priya can teleport it back');
        await expect(page.getByTestId('on-computer-badge')).toHaveText("On Priya's computer");
        await expect(page.getByTestId('teleport-up-card')).toHaveCount(0);
        await expect(page.getByTestId('held-events')).toContainText('Waiting for Priya.');

        await page.getByTestId('overview-fold-summary').click();
        await expect(page.getByTestId('environment-sandbox-state')).toContainText("This thread is on Priya's computer");
        await expect(page.getByTestId('environment-sandbox-state')).not.toContainText('your computer');

        await page.getByTestId('thread-menu').click();
        await expect(page.getByTestId('thread-menu-copy-link')).toBeVisible();
        await expect(page.getByTestId('thread-menu-teleport')).toHaveCount(0);
    });

    test('the open dialog follows the thread to the computer, says so and closes itself', async ({ yak, page, live }) => {
        await yak.open('thread/cards/teleport-from-yak');
        await expect.poll(() => live.hasSubscriber('private-thread.thread01')).toBe(true);
        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-teleport').click();
        const dialog = page.getByTestId('teleport-dialog');
        await expect(dialog.getByTestId('teleport-live-line')).toContainText('Waiting for your computer');

        // The command ran, and the thread waits for the turn.
        Object.assign(yak.props.teleport, { state: 'teleporting', runningTurn: true });
        yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'move-1' });
        await expect(dialog.getByTestId('teleport-moving')).toContainText('Yak finishes its turn first');
        await expect(dialog.getByTestId('teleport-dialog-stop-now')).toBeVisible();

        const arrived = savedPage('thread/cards/teleport-on-computer').props;
        yak.props.teleport = arrived.teleport;
        yak.props.composer = arrived.composer;
        yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'move-2' });
        await expect(dialog.getByTestId('teleport-arrived')).toContainText('Teleported to Work Mac');
        await expect(dialog).not.toContainText('/yak:yak teleport');

        await page.clock.fastForward(3000);
        await expect(dialog).toHaveCount(0);
        await expect(page.getByTestId('teleport-card')).toBeVisible();
    });

    test('the open dialog follows the thread back to Yak', async ({ yak, page, live }) => {
        await yak.open('thread/cards/teleport-on-computer');
        await expect.poll(() => live.hasSubscriber('private-thread.thread01')).toBe(true);
        await page.getByTestId('teleport-up-card').click();
        const dialog = page.getByTestId('teleport-dialog');
        await expect(dialog.getByTestId('teleport-live-line')).toContainText('Waiting for Work Mac');

        const back = savedPage('thread/cards/teleport-from-yak').props;
        yak.props.teleport = back.teleport;
        yak.props.composer = back.composer;
        yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'move-3' });
        await expect(dialog.getByTestId('teleport-arrived')).toContainText('Back on Yak');

        await page.clock.fastForward(3000);
        await expect(dialog).toHaveCount(0);
        await expect(page.getByTestId('thread-composer')).toBeVisible();
    });

    test('says why a teleport failed, and offers the command again', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-from-yak', ({ teleport }) => {
            teleport.failure = { code: 'expired', message: 'Your computer went offline.' };
        });

        await expect(page.getByTestId('teleport-notice')).toContainText('Your computer went offline. The thread is still on Yak.');
        await page.getByTestId('teleport-try-again').click();
        await expect(page.getByTestId('teleport-dialog').getByTestId('teleport-failure')).toContainText('Your computer went offline.');
        await expect(page.getByTestId('teleport-command')).toBeVisible();
    });

    test('opens the command dialog from the waiting banner', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-waiting-for-computer');

        await expect(page.getByTestId('teleport-notice')).toContainText('yak teleport thread01');
        await page.getByTestId('teleport-show-command').click();

        await expect(page.getByTestId('teleport-dialog')).toBeVisible();
    });

    test('offers stop now while a teleport waits for a running turn', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-waits-for-turn');

        await expect(page.getByTestId('teleport-notice')).toContainText('is waiting for this turn to finish');
        await expect(page.getByTestId('teleport-stop-now')).toBeVisible();
    });

    test('says that the thread is on its way when no turn runs', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-waits-for-turn', ({ teleport }) => {
            teleport.runningTurn = false;
        });

        await expect(page.getByTestId('teleport-notice')).toContainText('On its way to a computer');
        await expect(page.getByTestId('teleport-stop-now')).toHaveCount(0);
    });

    test('Cancel teleport in the dialog cancels a move that is under way, and closes the dialog', async ({ yak, page, live }) => {
        await yak.open('thread/cards/teleport-from-yak');
        await expect.poll(() => live.hasSubscriber('private-thread.thread01')).toBe(true);
        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-teleport').click();
        yak.props.teleport.state = 'teleporting';
        yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'move-1' });
        await expect(page.getByTestId('teleport-moving')).toBeVisible();

        yak.answer('DELETE', '/threads/thread01/teleport-request', () => {
            yak.props.teleport.state = 'none';
        });
        await page.getByTestId('teleport-cancel').click();

        await yak.waitForSent('DELETE', '/threads/thread01/teleport-request');
        await expect(page.getByTestId('teleport-dialog')).toHaveCount(0);
        await expect(page.getByTestId('teleport-notice')).toHaveCount(0);
    });

    test('shows the environment note and the divider after a teleport up and one back down', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-there-and-back');

        await expect(page.getByTestId('side-switch-divider')).toHaveCount(2);
        await expect(page.getByText('Moved from your computer to Yak')).toBeVisible();
        await expect(page.getByText('Moved from Yak to your computer')).toBeVisible();
        await expect(page.getByTestId('environment-note')).toContainText('Environment changed: your computer to Yak');
        await expect(page.getByTestId('environment-note-rows')).toHaveCount(0);
        await page.getByTestId('environment-note-toggle').click();
        await expect(page.getByTestId('environment-note-rows').getByRole('listitem').first()).toBeVisible();
    });
});

test.describe('the environment rows', () => {
    test('show the pull request badge, the deployment host and the branch', async ({ yak, page }) => {
        await yak.open('thread/cards/environment');

        await expect(page.getByTestId('environment-pull-request')).toContainText('#12');
        await expect(page.getByTestId('environment-pull-request')).toContainText('Open');
        await expect(page.getByTestId('environment-deployment')).toContainText('importer.preview.example.com');
        await expect(page.getByTestId('environment-branch')).toContainText('yak/importer');
    });

    test('leave out rows that have no value', async ({ yak, page }) => {
        await yak.open('thread/working');
        await page.getByTestId('overview-fold-summary').click();

        await expect(page.getByTestId('environment-visibility')).toBeVisible();
        await expect(page.getByTestId('environment-pull-request')).toHaveCount(0);
        await expect(page.getByTestId('environment-deployment')).toHaveCount(0);
    });

    test('say whose Claude account a shared thread runs on', async ({ yak, page }) => {
        await yak.open('thread/cards/environment');

        await expect(page.getByTestId('environment-account')).toContainText("Runs on Priya's Claude account.");
        await expect(page.getByTestId('environment-account')).toContainText('Requests from everyone use it.');
    });

    test('switch the Claude account from the side panel, and back while the turn still runs on the earlier one', async ({ yak, page }) => {
        await yak.open('thread/cards/usage-limit-switch', (props) => {
            props.notice = null;
        });
        const environment = yak.answers['/threads/thread01/environment'];
        const personal = environment.accountOptions.find((option: { name: string }) => option.name === 'Personal');
        const side = environment.accountOptions.find((option: { name: string }) => option.name === 'Side projects');
        Object.assign(personal, { state: 'ready', fiveHour: 92, resetsAt: null });
        yak.append('thread', { status: 'open', sandboxState: 'none', runnerState: 'idle', blockedReason: null, showKey: 'nearly-out' });
        yak.props.thread.title = 'Add rate limit headers to the API';
        const account = page.getByTestId('environment-account');
        const finish = (id: number): void => {
            yak.props.actionRuns = { 'thread.switch-account': { id, kind: 'thread.switch-account', status: 'done', message: null, result: null, startedAt: '2026-03-02T09:30:01+00:00', finishedAt: '2026-03-02T09:30:02+00:00' } };
        };
        yak.answer('PUT', '/threads/thread01/account', (sent) => {
            const isBack = sent.body.claude_account_id === personal.id;
            environment.account.name = isBack ? 'Personal' : 'Side projects';
            environment.finishingAccount = isBack ? null : { id: personal.id, name: 'Personal' };
            personal.isCurrent = isBack;
            side.isCurrent = !isBack;
            finish(isBack ? 32 : 31);
        });

        await expect(account).toContainText('92% of the 5-hour limit used');
        await account.getByTestId('switch-account').click();
        await page.getByRole('menuitem', { name: 'Side projects' }).click();

        await expect(account).toContainText('Side projects');
        await expect(account).toContainText('Next turn');
        await expect(account).toContainText('This turn ends on Personal.');
        await account.getByTestId('switch-account-undo').click();

        await expect(account).not.toContainText('Next turn');
        expect(yak.sentTo('PUT', '/threads/thread01/account').map((sent) => sent.body.claude_account_id)).toEqual([side.id, personal.id]);
    });

    test('says how to get a second account, and shows no switch to a person who cannot use it', async ({ yak, page }) => {
        await yak.open('thread/cards/usage-limit-switch', undefined, undefined, (saved) => {
            const environment = saved.answers!['/threads/thread01/environment'];
            environment.accountOptions = environment.accountOptions.filter((option: { isCurrent: boolean }) => option.isCurrent);
        });
        await page.getByTestId('environment-account').getByTestId('switch-account').click();
        await expect(page.getByTestId('switch-account-menu')).toContainText('You have no other account to switch to.');
        await expect(page.getByRole('link', { name: 'Add a Claude account' })).toHaveAttribute('href', /claude-accounts/);

        yak.answers['/threads/thread01/environment'].accountOptions = null;
        await page.reload();
        await expect(page.getByTestId('environment-account')).toContainText('Personal');
        await expect(page.getByTestId('environment-account').getByTestId('switch-account')).toHaveCount(0);
    });
});
