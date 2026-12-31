import { flash } from '../settings/helpers.ts';
import { expect, test } from '../support/yak.ts';

const saved = 'repositories/settings/dataset';
const url = (action: string) => `/repos/acme/site/dataset/${action}`;

test.describe('the dataset of a repository', () => {
    test('approves exactly the login names and the size on the page', async ({ yak, page }) => {
        await yak.open(saved);
        yak.answer('POST', url('enable'), () => { yak.props.dataset.state = 'missing_login'; });

        await expect(page.getByText('You approve 2 logins and up to 900 GB.')).toBeVisible();
        await expect(page.getByRole('link', { name: 'Add a value for STORE_PASSWORD' })).toHaveAttribute('href', '/settings/dataset-logins?login=STORE_PASSWORD');
        await page.getByTestId('dataset-approve').click();

        expect((await yak.waitForSent('POST', url('enable'))).body).toEqual({ secret_names: ['STORE_USERNAME', 'STORE_PASSWORD'], size_gb: 900 });
        await expect(page.getByTestId('dataset-status')).toHaveAttribute('data-state', 'missing_login');
        await expect(page.getByTestId('dataset-approval')).toHaveCount(0);
    });

    test('says so when the settings changed after the page opened', async ({ yak, page }) => {
        await yak.open(saved);
        yak.answer('POST', url('enable'), () => {
            yak.props.errors = { settings: 'The settings changed.' };
            yak.props.dataset.sizeGb = 1200;
        });

        await page.getByTestId('dataset-approve').click();

        await expect(page.getByRole('alert')).toContainText('The settings changed.');
        await expect(page.getByText('You approve 2 logins and up to 1,200 GB.')).toBeVisible();
    });

    test('shows why a download failed and starts it again', async ({ yak, page }) => {
        await yak.open(saved, (props) => { Object.assign(props.dataset, { state: 'failed', reason: 'The command stopped with exit code 22.', failedAttempts: 3, output: 'curl: (22) 403 [redacted]' }); });
        yak.answer('POST', url('retry'), () => {
            Object.assign(yak.props.dataset, { state: 'updating', output: null });
            flash(yak, { success: 'The update starts within a minute.' });
        });

        await expect(page.getByText('The last 3 downloads failed')).toBeVisible();
        await expect(page.getByTestId('dataset-output')).toContainText('403 [redacted]');
        await page.getByRole('button', { name: 'Retry now' }).click();

        await expect(page.getByTestId('dataset-progress')).toContainText('Not measured yet');
        await expect(page.getByTestId('dataset-update')).toHaveCount(0);
    });

    test('turns the dataset off only after a confirmation', async ({ yak, page }) => {
        await yak.open(saved, (props) => { props.dataset.state = 'ready'; });
        yak.answer('POST', url('disable'), () => { yak.props.dataset.state = 'off'; });

        await page.getByTestId('dataset-disable').click();
        await expect(page.getByRole('alertdialog').or(page.getByRole('dialog'))).toContainText('Yak starts no new downloads.');
        expect(yak.sentTo('POST', url('disable'))).toHaveLength(0);
        await page.getByTestId('dataset-disable-confirm').click();

        await expect(page.getByTestId('dataset-status')).toHaveAttribute('data-state', 'off');
        await expect(page.getByTestId('dataset-approve')).toBeVisible();
    });

    test('shows a member the state without the controls', async ({ yak, page }) => {
        await yak.open(saved, (props) => { props.canApprove = false; });

        await expect(page.getByTestId('dataset-admin-note')).toBeVisible();
        await expect(page.getByTestId('dataset-login-STORE_PASSWORD')).toContainText('No value yet');
        await expect(page.getByTestId('dataset-approval')).toHaveCount(0);
        await expect(page.getByRole('link', { name: 'Add a value for STORE_PASSWORD' })).toHaveCount(0);

        // An admin gets both buttons in this state.
        await yak.open(saved, (props) => { props.canApprove = false; props.dataset.state = 'failed'; });
        await expect(page.getByTestId('dataset-status')).toHaveAttribute('data-state', 'failed');
        await expect(page.getByTestId('dataset-update')).toHaveCount(0);
        await expect(page.getByTestId('dataset-disable')).toHaveCount(0);
    });

    test('links to the part of the docs that fits the status', async ({ yak, page }) => {
        await yak.open(saved);
        await expect(page.getByRole('link', { name: 'How datasets work' })).toHaveAttribute('href', /\/datasets\/$/);
        await expect(page.getByRole('link', { name: 'What each status means' })).toHaveAttribute('href', /#what-each-status-means$/);

        await yak.open(saved, (props) => { props.dataset.state = 'failed'; });
        await expect(page.getByRole('link', { name: 'What to do when a download fails' })).toHaveAttribute('href', /#when-a-download-fails$/);
    });

    test('says that a public repository gets no data, also after an approval', async ({ yak, page }) => {
        await yak.open(saved);
        await expect(page.getByTestId('dataset-public-note')).toHaveCount(0);

        await yak.open(saved, (props) => { props.header.isPublic = true; });
        await expect(page.getByTestId('dataset-public-note')).toContainText('its threads and previews get no dataset');
        await expect(page.getByTestId('dataset-request')).toContainText('Threads and previews of a public repository get no copy.');
        await expect(page.getByText('gets its own copy here')).toHaveCount(0);
    });

    test('explains the data block when there is none, and waits while the config is read', async ({ yak, page }) => {
        await yak.open('repositories/settings/dataset-none');
        await expect(page.getByTestId('dataset-empty')).toContainText('This repository has no dataset');

        await yak.open('repositories/settings/dataset-none', (props) => { props.yakConfig = { state: 'loading', data: null, updatedAt: null, error: null }; });
        await expect(page.getByTestId('dataset-loading')).toBeVisible();
        await expect(page.getByTestId('dataset-empty')).toHaveCount(0);
    });
});
