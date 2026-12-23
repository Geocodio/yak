import { expect, test } from '../support/yak.ts';

test.describe('teleport', () => {
    test('shows the dialog with the command for a thread that Yak owns', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-from-yak');

        await page.getByTestId('overview-fold-summary').click();
        await page.getByTestId('teleport-button').click();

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

        await page.getByTestId('overview-fold-summary').click();
        await page.getByTestId('teleport-button').click();

        await expect(page.getByTestId('teleport-dialog')).toBeVisible();
        await expect(page.getByTestId('teleport-install-command')).toBeVisible();
        await expect(page.getByTestId('teleport-command')).toHaveCount(0);
    });

    test('a private thread asks before Done lets the teleport push, and cancel sends nothing', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-from-yak', (props) => {
            props.publishWarning = true;
        });

        await page.getByTestId('overview-fold-summary').click();
        await page.getByTestId('teleport-button').click();
        await page.getByTestId('teleport-done').click();
        const question = page.getByTestId('private-publish-dialog');
        await expect(question).toContainText('It moves through its branch on GitHub');
        await question.getByRole('button', { name: 'Cancel' }).click();

        await expect(question).toBeHidden();
        expect(yak.sentTo('POST', '/threads/thread01/teleport-request')).toHaveLength(0);

        await page.getByTestId('teleport-done').click();
        await page.getByTestId('private-publish-confirm').click();

        expect((await yak.waitForSent('POST', '/threads/thread01/teleport-request')).body).toMatchObject({ acknowledged_private_publish: true });
    });

    test('shows the on-device notice and the held events, and the dialog to teleport back', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-on-computer');

        await expect(page.getByTestId('teleport-notice')).toContainText('On Work Mac since');
        await expect(page.getByTestId('teleport-up-banner')).toBeVisible();
        await expect(page.getByTestId('teleport-show-command')).toHaveCount(0);
        await expect(page.getByTestId('held-events-count')).toHaveText('1');
        await expect(page.getByTestId('held-events')).toBeVisible();
        await expect(page.getByTestId('held-event-card')).toContainText('CI failed on the pull request');

        await page.getByTestId('overview-fold-summary').click();
        await page.getByTestId('teleport-up').click();

        await expect(page.getByTestId('teleport-dialog')).toBeVisible();
        await expect(page.getByTestId('teleport-command')).toContainText('/yak:yak teleport');
        await expect(page.getByTestId('teleport-command-with-message')).toBeVisible();
        await expect(page.getByTestId('teleport-dialog')).toContainText('read-only');
    });

    test('shows a teammate who has the thread, without a teleport button', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-teammate');

        await expect(page.getByTestId('teleport-notice')).toContainText('Priya Shah has this on their computer');
        await expect(page.getByTestId('teleport-notice')).toContainText('Only Priya can teleport it back');
        await expect(page.getByTestId('teleport-up-banner')).toHaveCount(0);
        await expect(page.getByTestId('held-events')).toContainText('It told Priya.');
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

        await page.getByTestId('overview-fold-summary').click();

        await expect(page.getByTestId('environment-account')).toContainText("Runs on Priya's Claude account.");
        await expect(page.getByTestId('environment-account')).toContainText('Requests from everyone use it.');
    });
});
